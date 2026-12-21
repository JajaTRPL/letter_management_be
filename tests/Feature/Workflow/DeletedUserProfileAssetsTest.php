<?php

namespace Tests\Feature\Workflow;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Deleting an account removes its pas foto / tanda tangan files from the
 * public disk, keeping any file another account still points at.
 */
class DeletedUserProfileAssetsTest extends TestCase
{
    use RefreshDatabase;
    use WorkflowTestHelpers;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
    }

    public function test_deleting_mahasiswa_removes_pas_foto_and_tanda_tangan(): void
    {
        Storage::disk('public')->put('profiles/fotos/student.jpg', 'foto');
        Storage::disk('public')->put('profiles/signatures/student.png', 'ttd');
        Storage::disk('public')->put('profiles/fotos/other.jpg', 'other');

        [$student] = $this->completeMahasiswa([], [
            'pas_foto_path' => '/storage/profiles/fotos/student.jpg',
            'tanda_tangan_path' => '/api/storage/profiles/signatures/student.png',
        ]);

        $this->actingAs($this->primarySuperAdmin(), 'sanctum')
            ->deleteJson("/api/super-admin/users/{$student->id}")
            ->assertOk();

        $this->assertDatabaseMissing('users', ['id' => $student->id]);
        Storage::disk('public')->assertMissing('profiles/fotos/student.jpg');
        Storage::disk('public')->assertMissing('profiles/signatures/student.png');
        Storage::disk('public')->assertExists('profiles/fotos/other.jpg');
    }

    public function test_deleting_staff_removes_photo_signature_and_stamped_signature(): void
    {
        $kadep = $this->akademik('kadep', [
            'photo_path' => '/storage/profiles/fotos/kadep.jpg',
            'signature_path' => '/storage/profiles/signatures/kadep.png',
        ]);
        Storage::disk('public')->put('profiles/fotos/kadep.jpg', 'foto');
        Storage::disk('public')->put('profiles/signatures/kadep.png', 'ttd');
        Storage::disk('public')->put("profiles/signatures-stamped/{$kadep->id}/cap.png", 'cap');

        $this->actingAs($this->primarySuperAdmin(), 'sanctum')
            ->deleteJson("/api/super-admin/users/{$kadep->id}")
            ->assertOk();

        Storage::disk('public')->assertMissing('profiles/fotos/kadep.jpg');
        Storage::disk('public')->assertMissing('profiles/signatures/kadep.png');
        Storage::disk('public')->assertMissing("profiles/signatures-stamped/{$kadep->id}/cap.png");
    }

    public function test_file_shared_with_another_account_is_kept(): void
    {
        Storage::disk('public')->put('profiles/fotos/shared.jpg', 'foto');

        [$student] = $this->completeMahasiswa([], ['pas_foto_path' => '/storage/profiles/fotos/shared.jpg']);
        $this->completeMahasiswa([], ['pas_foto_path' => 'profiles/fotos/shared.jpg']);

        $this->actingAs($this->primarySuperAdmin(), 'sanctum')
            ->deleteJson("/api/super-admin/users/{$student->id}")
            ->assertOk();

        Storage::disk('public')->assertExists('profiles/fotos/shared.jpg');
    }

    public function test_blocked_delete_keeps_files(): void
    {
        $admin = $this->primarySuperAdmin(['photo_path' => '/storage/profiles/fotos/admin.jpg']);
        Storage::disk('public')->put('profiles/fotos/admin.jpg', 'foto');

        // Deleting yourself is refused before anything is touched.
        $this->actingAs($admin, 'sanctum')
            ->deleteJson("/api/super-admin/users/{$admin->id}")
            ->assertForbidden();

        Storage::disk('public')->assertExists('profiles/fotos/admin.jpg');
    }
}
