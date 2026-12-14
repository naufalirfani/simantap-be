<?php

namespace Tests\Unit;

use App\Services\PenilaianSyncService;
use Illuminate\Support\Collection;
use Tests\TestCase;

class PenilaianSyncServiceTest extends TestCase
{
    public function test_get_nilai_diklat_kepemimpinan_diklat_fungsional_ignores_tanggal_sertifikat(): void
    {
        $service = new PenilaianSyncService();

        // Instruments tier mocking
        $instrumens = collect([
            (object) ['instrumen' => 'a. Jumlah Sertifikasi dalam 3 tahun terakhir sebanyak 3 kali atau lebih', 'skor' => 100.0],
            (object) ['instrumen' => 'b. Jumlah Sertifikasi dalam 3 tahun terakhir sebanyak 1-2 kali', 'skor' => 80.0],
            (object) ['instrumen' => 'c. Jumlah Sertifikasi dalam 3 tahun terakhir sebanyak 0 kali', 'skor' => 0.0],
        ]);

        // Diklat fungsional record without tanggalSertifikat or with old tanggalSertifikat (over 3 years ago)
        $riwayatSertifikasi = [
            [
                'jenisKursusSertifikat' => 'DIKLAT FUNGSIONAL',
                'namaKursus' => 'Diklat Fungsional A',
                'tanggalSertifikat' => '01-01-2010', // Very old date
            ],
            [
                'jenisKursusSertifikat' => 'DIKLAT FUNGSIONAL',
                'namaKursus' => 'Diklat Fungsional B',
                // No tanggalSertifikat
            ],
        ];

        // Normal sertifikasi (within 3 years)
        $riwayatDiklat = [
            [
                'jenisKursusSertifikat' => 'DIKLAT STRUKTURAL',
                'namaKursus' => 'Diklat Pim III',
            ],
        ];

        // Total count should be 2 (fungsional) + 1 (diklat) = 3 -> skor 100.0
        $nilai = $service->getNilaiDiklatKepemimpinan($riwayatDiklat, $riwayatSertifikasi, $instrumens);

        $this->assertEquals(100.0, $nilai);
    }

    public function test_get_nilai_diklat_kepemimpinan_considers_masa_berlaku_sert_selesai(): void
    {
        $service = new PenilaianSyncService();

        $instrumens = collect([
            (object) ['instrumen' => 'a. Jumlah Sertifikasi dalam 3 tahun terakhir sebanyak 3 kali atau lebih', 'skor' => 100.0],
            (object) ['instrumen' => 'b. Jumlah Sertifikasi dalam 3 tahun terakhir sebanyak 1-2 kali', 'skor' => 80.0],
            (object) ['instrumen' => 'c. Jumlah Sertifikasi dalam 3 tahun terakhir sebanyak 0 kali', 'skor' => 0.0],
        ]);

        $riwayatSertifikasi = [
            // 1. tanggalSertifikat 4 years ago, but masaBerlakuSertSelesai 1 year ago (valid <= 3 years) -> should count
            [
                'jenisKursusSertifikat' => 'SERTIFIKASI PROFESI',
                'namaKursus' => 'Sertifikasi BNSP',
                'tanggalSertifikat' => now()->subYears(4)->format('d-m-Y'),
                'masaBerlakuSertSelesai' => now()->subYears(1)->format('d-m-Y'),
            ],
            // 2. tanggalSertifikat 5 years ago, but masaBerlakuSertSelesai in the future (active) -> should count
            [
                'jenisKursusSertifikat' => 'SERTIFIKASI KOMPETENSI',
                'namaKursus' => 'Cloud Certification',
                'tanggalSertifikat' => now()->subYears(5)->format('d-m-Y'),
                'masaBerlakuSertSelesai' => now()->addYears(2)->format('d-m-Y'),
            ],
            // 3. tanggalSertifikat 5 years ago and masaBerlakuSertSelesai 4 years ago (> 3 years ago) -> should NOT count
            [
                'jenisKursusSertifikat' => 'SERTIFIKASI KEAHLIAN',
                'namaKursus' => 'Old Expired Cert',
                'tanggalSertifikat' => now()->subYears(5)->format('d-m-Y'),
                'masaBerlakuSertSelesai' => now()->subYears(4)->format('d-m-Y'),
            ],
            // 4. tanggalSertifikat within 3 years, masaBerlakuSertSelesai null -> should count
            [
                'jenisKursusSertifikat' => 'SERTIFIKASI TEKNIS',
                'namaKursus' => 'Recent Cert No End Date',
                'tanggalSertifikat' => now()->subYears(2)->format('d-m-Y'),
                'masaBerlakuSertSelesai' => null,
            ],
        ];

        // Total counted sertifikasi: 1 (BNSP) + 1 (Cloud) + 1 (Recent) = 3 -> skor 100.0
        $nilai = $service->getNilaiDiklatKepemimpinan([], $riwayatSertifikasi, $instrumens);
        $this->assertEquals(100.0, $nilai);

        // If we only take the first record (1 valid sertifikasi) -> tier 1-2 kali -> skor 80.0
        $nilaiSingle = $service->getNilaiDiklatKepemimpinan([], [$riwayatSertifikasi[0]], $instrumens);
        $this->assertEquals(80.0, $nilaiSingle);

        // If we only take the expired record -> tier 0 kali -> skor 0.0
        $nilaiExpired = $service->getNilaiDiklatKepemimpinan([], [$riwayatSertifikasi[2]], $instrumens);
        $this->assertEquals(0.0, $nilaiExpired);
    }

    public function test_record_api_hit_progress_does_not_throw_exception(): void
    {
        $service = new PenilaianSyncService();
        $reflection = new \ReflectionClass($service);
        $method = $reflection->getMethod('recordApiHitProgress');
        $method->setAccessible(true);

        // Should execute smoothly without throwing an undefined method or DB exception
        $this->expectNotToPerformAssertions();
        $method->invoke($service, 'SKP API', '199001012020011001');
    }

    public function test_resolve_kegiatan_pegawai_jumlah_jp(): void
    {
        $service = new PenilaianSyncService();
        $reflection = new \ReflectionClass($service);
        $method = $reflection->getMethod('resolveKegiatanPegawaiJumlahJp');
        $method->setAccessible(true);

        // 1. Explicit jumlah_jp > 0 (top-level or nested in kegiatan) should be used directly
        $this->assertEquals(4.0, $method->invoke($service, [
            'jumlah_jp' => 4,
            'kegiatan' => ['jam_mulai' => '08:00:00', 'jam_selesai' => '11:00:00'],
        ]));
        $this->assertEquals(2.0, $method->invoke($service, [
            'kegiatan' => ['jumlah_jp' => 2, 'jam_mulai' => '10:00:00', 'jam_selesai' => '15:00:00'],
        ]));

        // 2. jumlah_jp null / empty / 0 -> calculate from jam_mulai & jam_selesai (1 JP = 90 minutes)
        // 10:00 to 13:00 = 180 minutes = 2.0 JP
        $this->assertEquals(2.0, $method->invoke($service, [
            'jumlah_jp' => null,
            'kegiatan' => ['jam_mulai' => '10:00:00', 'jam_selesai' => '13:00:00'],
        ]));

        // 08:30 to 10:00 = 90 minutes = 1.0 JP
        $this->assertEquals(1.0, $method->invoke($service, [
            'jumlah_jp' => '',
            'kegiatan' => ['jam_mulai' => '08:30:00', 'jam_selesai' => '10:00:00'],
        ]));

        // 09:00 to 11:15 = 135 minutes = 1.5 JP
        $this->assertEquals(1.5, $method->invoke($service, [
            'jumlah_jp' => 0,
            'jam_mulai' => '09:00',
            'jam_selesai' => '11:15',
        ]));

        // 3. Missing jam_mulai/jam_selesai or invalid range -> 0.0
        $this->assertEquals(0.0, $method->invoke($service, [
            'jumlah_jp' => 0,
            'kegiatan' => ['jam_mulai' => null, 'jam_selesai' => null],
        ]));
    }

    public function test_extract_master_pegawai_data_and_jenis_diklat_mapping(): void
    {
        $sampleMaster = [
            'nip' => '198210112007122001',
            'raw_json' => [
                'data' => [
                    'data' => [
                        'nipBaru' => '198210112007122001',
                        'tkPendidikanTerakhir' => 'S-1/Sarjana',
                    ],
                ],
            ],
            'riwayat' => [
                'skp' => [
                    ['raw_json' => ['tahun' => '2024', 'kuadranKinerja' => 'BAIK']],
                ],
                'hukdis' => [
                    'data_hukdis_json' => json_encode(['code' => 200, 'data' => ['code' => 1, 'data' => null]]),
                ],
                'jabatan' => [
                    ['raw_json' => ['id' => 'jab-1', 'jenisJabatan' => '2']],
                ],
                'pendidikan' => [
                    ['raw_json' => ['id' => 'pend-1', 'pendidikanNama' => 'S-1 EKONOMI']],
                ],
                'pelatihan' => [
                    [
                        'kategori' => 'diklat',
                        'raw_json' => ['id' => 'd-1', 'latihanStrukturalId' => '2', 'nomor' => '001/PKP/2022', 'latihanStrukturalNama' => 'PKP'],
                    ],
                    [
                        'kategori' => 'diklat',
                        'raw_json' => ['id' => 'd-2', 'latihanStrukturalId' => '8', 'nomor' => '002/LATSAR/2025', 'latihanStrukturalNama' => 'LATSAR CPNS'],
                    ],
                    [
                        'kategori' => 'kursus',
                        'raw_json' => ['id' => 'k-1', 'jenisDiklatId' => '3', 'jenisKursusSertifikat' => 'DIKLAT TEKNIS'],
                    ],
                    [
                        'kategori' => 'kursus',
                        'raw_json' => ['id' => 'k-2', 'jenisDiklatId' => '', 'jenisKursusSertifikat' => 'SEMINAR/WORKSHOP/SEJENISNYA'],
                    ],
                    [
                        'kategori' => 'kursus',
                        'raw_json' => ['id' => 'k-3', 'jenisDiklatId' => '2', 'jenisKursusSertifikat' => 'Sertifikat Unknown', 'namaKursus' => 'Pelatihan Fungsional'],
                    ],
                ],
                'sertifikasi' => [
                    ['raw_json' => ['id' => 's-1', 'noSertifikat' => 'SERT-01', 'namaSertifikasi' => 'Uji Kompetensi']],
                ],
            ],
        ];

        $extracted = PenilaianSyncService::extractMasterPegawaiData($sampleMaster);

        $this->assertEquals('S-1/Sarjana', $extracted['json']['tkPendidikanTerakhir']);
        $this->assertCount(1, $extracted['riwayat_skp']);
        $this->assertSame([], $extracted['riwayat_hukdis']);
        $this->assertCount(1, $extracted['riwayat_jabatan']);
        $this->assertCount(1, $extracted['riwayat_pendidikan']);
        // k-3 (jenisDiklatId=2) should be routed to riwayat_diklat, not kursus
        $this->assertCount(2, $extracted['riwayat_diklat']);
        $this->assertCount(1, $extracted['riwayat_sertifikasi']);
        $this->assertCount(2, $extracted['kursus']);
        $this->assertEquals('Diklat Teknis', $extracted['kursus'][0]['jenisDiklat']);
        $this->assertEquals('Seminar/Workshop/Sejenisnya', $extracted['kursus'][1]['jenisDiklat']);
        $this->assertTrue(PenilaianSyncService::isDiklatFungsionalRecord($extracted['riwayat_diklat'][1]));
    }
}
