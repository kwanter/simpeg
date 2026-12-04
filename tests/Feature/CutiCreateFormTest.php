<?php

namespace Tests\Feature;

use App\Models\Pegawai;
use Tests\SimpegTestCase;

class CutiCreateFormTest extends SimpegTestCase
{
    public function test_create_form_offers_each_linked_approver_with_their_pegawai_uuid(): void
    {
        $user = $this->createUserWithRole('user');
        $user->givePermissionTo('create cuti');
        $pimpinan = Pegawai::where('nip', $this->createUserWithRole('pimpinan')->nip)->firstOrFail();
        $atasan = Pegawai::where('nip', $this->createUserWithRole('atasan-pimpinan')->nip)->firstOrFail();

        $this->actingAs($user)
            ->get(route('cuti.create'))
            ->assertOk()
            ->assertSee('value="'.$pimpinan->uuid.'"', false)
            ->assertSee('value="'.$atasan->uuid.'"', false);
    }
}
