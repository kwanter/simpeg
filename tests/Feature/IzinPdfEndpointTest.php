<?php

namespace Tests\Feature;

use App\Models\Izin;
use App\Models\Pegawai;
use App\Support\IzinType;
use Barryvdh\DomPDF\PDF;
use Illuminate\Http\Response;
use Mockery;
use Tests\SimpegTestCase;

class IzinPdfEndpointTest extends SimpegTestCase
{
    private function expectPdfDownload(Izin $izin, string $template, string $filename): void
    {
        $pdf = Mockery::mock(PDF::class)->makePartial();
        $pdf->shouldReceive('download')->once()->with($filename)->andReturn(new Response('pdf-content'));

        \PDF::shouldReceive('loadView')
            ->once()
            ->with($template, Mockery::on(fn (array $data): bool => $data['izin']->uuid === $izin->uuid))
            ->andReturn($pdf);
    }

    public function test_approved_owner_downloads_pdf_using_type_template_and_letter_number_filename(): void
    {
        $owner = $this->createUserWithRole('user', ['nip' => 'PDF-OWNER-001'], ['nama' => 'Ayu Test']);
        $pegawai = Pegawai::where('nip', $owner->nip)->firstOrFail();
        $izin = Izin::factory()->create([
            'pegawai_uuid' => $pegawai->uuid,
            'jenis_izin' => IzinType::KELUAR_KANTOR,
            'status' => 'Disetujui',
            'verifikasi_atasan' => 'Disetujui',
            'no_surat_izin' => 'IZIN-2026-001',
        ]);
        $pdf = Mockery::mock(PDF::class)->makePartial();
        $pdf->shouldReceive('download')
            ->once()
            ->with('Surat_Izin_Ayu Test_IZIN-2026-001.pdf')
            ->andReturn(new Response('pdf-content'));

        \PDF::shouldReceive('loadView')
            ->once()
            ->with('izin.pdf-keluar-kantor', Mockery::on(fn (array $data): bool => $data['izin']->uuid === $izin->uuid))
            ->andReturn($pdf);

        $response = $this->actingAs($owner)->get(route('izin.pdf', $izin->uuid));

        $response->assertOk()->assertSee('pdf-content');
    }

    public function test_pulang_cepat_uses_the_shared_single_level_pdf_template(): void
    {
        $owner = $this->createUserWithRole('user');
        $pegawai = Pegawai::where('nip', $owner->nip)->firstOrFail();
        $izin = Izin::factory()->create([
            'pegawai_uuid' => $pegawai->uuid,
            'jenis_izin' => IzinType::PULANG_CEPAT,
            'status' => 'Disetujui',
            'no_surat_izin' => 'IZIN-2026-004',
        ]);
        $this->expectPdfDownload($izin, 'izin.pdf-keluar-kantor', 'Surat_Izin_'.$pegawai->nama.'_IZIN-2026-004.pdf');

        $this->actingAs($owner)->get(route('izin.pdf', $izin->uuid))->assertOk();
    }

    public function test_tidak_masuk_uses_its_dedicated_pdf_template(): void
    {
        $owner = $this->createUserWithRole('user');
        $pegawai = Pegawai::where('nip', $owner->nip)->firstOrFail();
        $izin = Izin::factory()->create([
            'pegawai_uuid' => $pegawai->uuid,
            'jenis_izin' => IzinType::TIDAK_MASUK,
            'status' => 'Disetujui',
            'no_surat_izin' => 'IZIN-2026-005',
        ]);
        $this->expectPdfDownload($izin, 'izin.pdf-tidak-masuk', 'Surat_Izin_'.$pegawai->nama.'_IZIN-2026-005.pdf');

        $this->actingAs($owner)->get(route('izin.pdf', $izin->uuid))->assertOk();
    }

    public function test_tidak_masuk_letter_prints_on_a_single_page(): void
    {
        $this->assertLetterPrintsOnASinglePage(IzinType::TIDAK_MASUK);
    }

    public function test_keluar_kantor_letter_prints_on_a_single_page(): void
    {
        $this->assertLetterPrintsOnASinglePage(IzinType::KELUAR_KANTOR);
    }

    private function assertLetterPrintsOnASinglePage(string $jenisIzin): void
    {
        $owner = $this->createUserWithRole('user', [], ['nama' => 'Rachel Michelle Haryanti S.Kom., M.M.']);
        $pegawai = Pegawai::where('nip', $owner->nip)->firstOrFail();
        $atasan = Pegawai::where('nip', $this->createUserWithRole('atasan-pimpinan', [], ['nama' => 'Dra. Kunthara Bakti Marbun M.TI.'])->nip)->firstOrFail();
        $izin = Izin::factory()->create([
            'pegawai_uuid' => $pegawai->uuid,
            'atasan_pimpinan_uuid' => $atasan->uuid,
            'jenis_izin' => $jenisIzin,
            'status' => 'Disetujui',
            'verifikasi_atasan' => 'Disetujui',
            'no_surat_izin' => 'IZIN-2026-006',
            'alasan' => 'Mengurus keperluan keluarga yang mendesak di luar kota sehingga tidak dapat hadir di satuan kerja',
        ]);

        $pdf = $this->actingAs($owner)->get(route('izin.pdf', $izin->uuid))->assertDownload()->getContent();

        $this->assertSame(1, preg_match_all('#/Type\s*/Page(?!s)#', $pdf));
    }

    public function test_pdf_download_is_forbidden_when_letter_number_is_missing(): void
    {
        $owner = $this->createUserWithRole('user');
        $pegawai = Pegawai::where('nip', $owner->nip)->firstOrFail();
        $izin = Izin::factory()->create([
            'pegawai_uuid' => $pegawai->uuid,
            'status' => 'Disetujui Atasan',
            'verifikasi_atasan' => 'Disetujui',
            'no_surat_izin' => null,
        ]);

        $this->actingAs($owner)->get(route('izin.pdf', $izin->uuid))->assertForbidden();
    }

    public function test_pdf_generation_is_forbidden_without_approved_status_and_letter_number(): void
    {
        $owner = $this->createUserWithRole('user');
        $pegawai = Pegawai::where('nip', $owner->nip)->firstOrFail();
        $izin = Izin::factory()->create([
            'pegawai_uuid' => $pegawai->uuid,
            'status' => 'Diajukan',
            'no_surat_izin' => 'IZIN-2026-003',
        ]);

        $this->actingAs($owner)->get(route('izin.pdf', $izin->uuid))->assertForbidden();
    }

    public function test_slashed_letter_number_is_sanitized_in_the_download_filename(): void
    {
        $owner = $this->createUserWithRole('user', ['nip' => 'PDF-OWNER-002'], ['nama' => 'Ayu Test']);
        $pegawai = Pegawai::where('nip', $owner->nip)->firstOrFail();
        $izin = Izin::factory()->create([
            'pegawai_uuid' => $pegawai->uuid,
            'jenis_izin' => IzinType::KELUAR_KANTOR,
            'status' => 'Disetujui',
            'verifikasi_atasan' => 'Disetujui',
            'no_surat_izin' => 'W8-A1/IP/XI/2026',
        ]);

        $this->expectPdfDownload($izin, 'izin.pdf-keluar-kantor', 'Surat_Izin_Ayu Test_W8-A1-IP-XI-2026.pdf');

        $this->actingAs($owner)->get(route('izin.pdf', $izin->uuid))->assertOk();
    }
}
