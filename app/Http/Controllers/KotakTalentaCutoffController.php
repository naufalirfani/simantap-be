<?php

namespace App\Http\Controllers;

use App\Services\KotakTalentaCutoffService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class KotakTalentaCutoffController extends Controller
{
    public function show()
    {
        return response()->json([
            'success' => true,
            'data' => KotakTalentaCutoffService::getStatus(),
        ], Response::HTTP_OK);
    }

    public function update(Request $request)
    {
        $validated = $request->validate([
            'is_active' => 'required|boolean',
            'cutoff_date' => 'nullable|date_format:Y-m-d|required_if:is_active,true',
            'keterangan' => 'nullable|string|max:500',
        ]);

        $status = KotakTalentaCutoffService::saveSettings($validated);

        return response()->json([
            'success' => true,
            'data' => $status,
            'message' => 'Pengaturan cut-off perhitungan kotak talenta berhasil disimpan.',
        ], Response::HTTP_OK);
    }
}
