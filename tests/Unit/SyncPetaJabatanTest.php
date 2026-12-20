<?php

namespace Tests\Unit;

use App\Console\Commands\SyncPetaJabatan;
use Illuminate\Support\Facades\Http;
use ReflectionMethod;
use Tests\TestCase;

class SyncPetaJabatanTest extends TestCase
{
    public function test_fetch_peta_jabatan_uses_okk_api_and_extracts_data(): void
    {
        config()->set('services.okk.base_url', 'https://okk.dpd.go.id/apps-peta');
        config()->set('services.okk.token', 'test-okk-token');

        Http::fake([
            'https://okk.dpd.go.id/apps-peta/api-peta/v1/peta-jabatan?mode=st' => Http::response([
                'success' => true,
                'source' => 'all',
                'mode' => 'st',
                'format' => 'flat',
                'total' => 1,
                'data' => [
                    [
                        'id' => 'b20aed38-cabc-4492-98bb-02cb7e21eb57',
                        'parent_id' => '',
                        'source' => 'pusat',
                        'position_name' => 'Sekretaris Jenderal DPD RI',
                        'slug' => 'setjen',
                        'level' => 0,
                        'order_index' => 0,
                        'jenis_jabatan' => 'ESELON I / JPT Madya',
                        'kelas_jabatan' => '17',
                        'id_unit_organisasi' => 'Sekretariat Jenderal DPD RI',
                        'jabatan_id' => '2fdea669-abd6-4c21-b716-d64bbb52a4a9',
                        'kebutuhan' => 1,
                        'terisi' => 1,
                        'nip' => '70070207',
                        'nama' => 'H. Mohammad Iqbal, S.I.K., M.H.',
                        'members' => [],
                    ],
                ],
            ], 200),
        ]);

        $command = new SyncPetaJabatan();
        $fetch = new ReflectionMethod(SyncPetaJabatan::class, 'fetchPetaJabatan');
        $fetch->setAccessible(true);

        $data = $fetch->invoke($command);

        $this->assertIsArray($data);
        $this->assertCount(1, $data);
        $this->assertSame('Sekretaris Jenderal DPD RI', $data[0]['position_name']);

        Http::assertSent(function ($request) {
            return $request->url() === 'https://okk.dpd.go.id/apps-peta/api-peta/v1/peta-jabatan?mode=st'
                && $request->hasHeader('x-api-token', 'test-okk-token');
        });
    }

    public function test_extract_pejabat_combines_members_and_top_level_incumbent_without_duplicates(): void
    {
        $command = new SyncPetaJabatan();
        $extract = new ReflectionMethod(SyncPetaJabatan::class, 'extractPejabat');
        $extract->setAccessible(true);

        // Case 1: single incumbent on top-level nip/nama with empty members
        $single = $extract->invoke($command, [
            'nip' => '70070207',
            'nama' => 'H. Mohammad Iqbal, S.I.K., M.H.',
            'members' => [],
        ]);
        $this->assertSame([
            ['nip' => '70070207', 'name' => 'H. Mohammad Iqbal, S.I.K., M.H.'],
        ], $single);

        // Case 2: members populated + top-level duplicate nip
        $multi = $extract->invoke($command, [
            'nip' => '199701182025061001',
            'nama' => 'Khairil Azmi Ashari, S.Kom',
            'members' => [
                ['nip' => '199701182025061001', 'nama' => 'Khairil Azmi Ashari, S.Kom'],
                ['nip' => '200004202025061008', 'nama' => 'Naufal Irfani, S.T.'],
            ],
        ]);
        $this->assertSame([
            ['nip' => '199701182025061001', 'name' => 'Khairil Azmi Ashari, S.Kom'],
            ['nip' => '200004202025061008', 'name' => 'Naufal Irfani, S.T.'],
        ], $multi);
    }

    public function test_normalize_uuid_preserves_valid_uuids_and_deterministically_converts_non_uuid_ids(): void
    {
        $command = new SyncPetaJabatan();
        $normalize = new ReflectionMethod(SyncPetaJabatan::class, 'normalizeUuid');
        $normalize->setAccessible(true);

        $this->assertNull($normalize->invoke($command, ''));
        $this->assertNull($normalize->invoke($command, null));

        $validUuid = '2500e116-c42a-4b59-9111-b7166c1f1897';
        $this->assertSame($validUuid, $normalize->invoke($command, $validUuid));

        $syntheticId = 'st-pel-2500e116-c42a-4b59-9111-b7166c1f1897-penata-kelola-sistem-dan-teknologi-informasi';
        $converted1 = $normalize->invoke($command, $syntheticId);
        $converted2 = $normalize->invoke($command, $syntheticId);

        $this->assertNotNull($converted1);
        $this->assertTrue(\Illuminate\Support\Str::isUuid($converted1));
        $this->assertSame($converted1, $converted2);
    }
}
