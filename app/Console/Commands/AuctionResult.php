<?php

namespace App\Console\Commands;

use App\Models\Auction;
use App\Models\Customer;
use App\Models\SppDetail;
use App\Models\Transaction;
use App\Models\Unit;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class AuctionResult extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'auction-result';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Generate Auction Result';

    /**
     * Execute the console command.
     */
    public function handle()
    {
        $response = Http::withHeaders([
            'Authorization' => 'Bearer ' . config('services.klik')['token'],
        ])->get('https://api.kliklelang.co.id/api/report/v3/hasil_lelang', [
            'date_start' => now()->subDay()->format("Y-m-d"),
            'date_end' => now()->subDay()->format("Y-m-d"),
            'id_mst_pembayaran_status' => 2
        ]);

        $results = $response["data"] ?? [];
        $chunkResults = collect($results)->chunk(100);

        DB::transaction(function () use ($chunkResults) {
            foreach ($chunkResults as $chunk) {
                $customers = collect();
                $auctions = collect();
                $units = collect();
                $transactions = collect();
                $now = now();

                foreach ($chunk as $customer) {
                    $customers->push([
                        'klik_bidder_id' => $customer["id_bidder"],
                        'ktp' => $customer["identitas_ktp"],
                        'name' => $customer["nama_ktp"],
                        'va_number' => $customer["nomor_va"],
                        'phone' => $customer["nomor_hp"] ?? null,
                        'address' => $customer["alamat_ktp"] ?? null,
                        'created_by' => 1,
                        'updated_at' => $now
                    ]);

                    foreach ($customer['lelang'] as $lelang) {
                        $auctions->push([
                            'customer_id' => $customer["id_bidder"],
                            'klik_auction_id' => $lelang['id_lelang'],
                            'auction_name' => $lelang['nama_lelang'],
                            'auction_date' => $lelang['tgl_lelang'],
                            'branch_id' => $lelang['id_cabang'],
                            'branch_name' => $lelang['balai_lelang'],
                            'created_by' => 1,
                            'updated_at' => $now
                        ]);

                        foreach ($lelang['unit'] as $unit) {
                            $hargaTerbentuk = $unit['harga'] - $unit['potongan_tiket'];
                            $titipanByad = round($hargaTerbentuk * 0.006);
                            $byadAmount = $titipanByad > 150000 ? 150000 : $titipanByad;
                            $feeAmount = round($hargaTerbentuk * 0.03);
                            $pphAmount = round($feeAmount * 0.02);
                            $netAmount = $feeAmount - $pphAmount;
                            $pejabatLelang = Str::afterLast($lelang['detail_pejabat_lelang']['nama'], " ");
                            if ($unit['refference_id'] == "-") {
                                $referenceId = null;
                                $paidDate = null;
                            } else {
                                $referenceId = $unit['refference_id'];
                                $paidDate = Carbon::parse($unit['tanggal_pembayaran'])->format("Y-m-d H:i:s");
                            }

                            $units->push([
                                'auction_id' => $lelang['id_lelang'],
                                'klik_unit_id' => $unit['id_unit'],
                                'lot_number' => $lelang['no_lot'],
                                'police_number' => $unit['nopol'],
                                'chassis_number' => $unit['noka'],
                                'engine_number' => $unit['nosin'],
                                'price' => $hargaTerbentuk,
                                'ticket_price' => $unit['potongan_tiket'],
                                'admin_fee' => $unit['biaya_admin'],
                                'final_price' => $unit['harga_total'],
                                'byad_amount' => $titipanByad,
                                'admin_amount' => $unit['biaya_admin'] - $byadAmount,
                                'fee_amount' => $feeAmount,
                                'pph_amount' => $pphAmount,
                                'net_amount' => $netAmount,
                                'pejabat_lelang' => $pejabatLelang,
                                'brand' => $unit['merk'],
                                'color' => $unit['warna'],
                                'year' => $unit['tahun'],
                                'no_lot' => $lelang['no_lot'],
                                'reference_id' => $referenceId,
                                'paid_date' => $paidDate,
                                'created_by' => 1,
                                'updated_at' => $now
                            ]);

                            foreach ($customer['transaksi'] ?? [] as $transaction) {
                                $transactions->push([
                                    'unit_id' => $unit['id_unit'],
                                    'date' => $transaction['tanggal_upload'],
                                    'receipt_link' => $transaction['url'],
                                    'created_by' => 1,
                                    'created_at' => $now,
                                    'updated_at' => $now
                                ]);
                            }
                        }
                    }
                }

                $unitIds = $units->pluck("klik_unit_id");
                $existingUnits = Unit::query()
                    ->select("id", "klik_unit_id")
                    ->whereIn("klik_unit_id", $unitIds)
                    ->get();
                $uniqueUnits = $units->reverse()->unique("klik_unit_id")->reverse()->values();

                Customer::upsert($customers->all(), ["klik_bidder_id"]);
                Auction::upsert($auctions->all(), ["customer_id", "klik_auction_id"]);

                if ($existingUnits->isNotEmpty()) {
                    $fixedUnitIds = SppDetail::query()
                        ->whereHas("payment_detail", function ($query) use ($existingUnits) {
                            $query->whereIn("unit_id", $existingUnits->pluck("id"));
                        })
                        ->pluck("unit_id");

                    if ($fixedUnitIds->isNotEmpty()) {
                        $fixedKlikUnitIds = $existingUnits
                            ->whereIn("id", $fixedUnitIds)
                            ->pluck("klik_unit_id");
                        $fixedUnits = $uniqueUnits->whereIn("klik_unit_id", $fixedKlikUnitIds)->all();
                        $otherUnits = $uniqueUnits->whereNotIn("klik_unit_id", $fixedKlikUnitIds)->all();

                        Unit::upsert($fixedUnits, ["klik_unit_id"], ["pejabat_lelang"]);
                        Unit::upsert($otherUnits, ["klik_unit_id"]);
                    } else {
                        Unit::upsert($uniqueUnits->all(), ["klik_unit_id"]);
                    }
                } else {
                    Unit::upsert($uniqueUnits->all(), ["klik_unit_id"]);
                }
                Transaction::insert($transactions->all());
            }
        });
    }
}
