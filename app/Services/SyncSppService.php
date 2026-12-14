<?php

namespace App\Services;

use App\Models\Spp;
use Illuminate\Support\Facades\Http;

class SyncSppService
{
    /**
     * Create a new class instance.
     */
    public function paid($sppIds, $pvNo, $payment)
    {
        $klikSppIds = Spp::whereIn("id", $sppIds)
            ->whereNotNull("klik_spp_id")
            ->get()
            ->pluck("klik_spp_id");

        if ($klikSppIds->isEmpty()) {
            return response()->json([
                "success" => false,
                "message" => "No SPP found to sync",
            ], 400);
        }

        //prod
        $response = Http::withHeaders([
            'Authorization' => 'Bearer ' . config('services.klik')['token'],
        ])->post('https://api.kliklelang.co.id/api/transaksi/v5/siskeu/sync-status-paid', [
             'nomor_pembayaran' => $pvNo,
            'paid_at' => now(),
            'paid_by' => auth()->user()->name,
            'spp_ids' => $klikSppIds,
        ]);

        //dev
        // $response = Http::withHeaders([
        //     'Authorization' => 'Bearer eyJhbGciOiJIUzI1NiIsInR5cCI6IkpXVCJ9.eyJhdXRob3JpemVkIjp0cnVlLCJjbGllbnRfaWQiOjE1NTA3LCJjbGllbnRfcGxhdGZvcm0iOiJtb2JpbGUiLCJjbGllbnRfcm9sZSI6InVzZXIiLCJjbGllbnRfdHlwZSI6InJlZ3VsZXIiLCJleHAiOjIwODYxNjE3NDN9.agXJOdVofDxZ8QP6ZG2AK__iVcUdBXF0GLZPZUnW_MM',
        // ])->post('https://api.devlmu.com/kliklelang/transaksi/api/transaksi/v5/siskeu/sync-status-paid', [
        //     'nomor_pembayaran' => $pvNo,
        //     'paid_at' => now(),
        //     'paid_by' => auth()->user()->name,
        //     'spp_ids' => $klikSppIds,
        // ]);

        if ($response->failed()) {
            $payment->is_sync = false;
            $payment->save();

            return response()->json([
                "success" => false,
                "message" => $response["api_message"],
            ], 400);
        }

        $payment->is_sync = true;
        $payment->save();

        return response()->json([
            "success" => true,
            "message" => 'Payment Voucher has been paid and SPP has been synced',
        ]);
    }
}
