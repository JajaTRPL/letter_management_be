<?php

namespace Tests\Feature\Workflow;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LetterApiRelationTrimmingTest extends TestCase
{
    use RefreshDatabase;
    use WorkflowTestHelpers;

    private function seedMagang(): array
    {
        [$student] = $this->completeMahasiswa([], [
            'no_hp' => '081234567890',
            'alamat_asal' => 'Jl. Rumah Asal 1',
            'alamat_domisili' => 'Kos Pogung 2',
            'pas_foto_path' => '/storage/profiles/fotos/student.jpg',
            'tanda_tangan_path' => '/storage/profiles/signatures/student.png',
        ]);
        $tendik = $this->tendikPersuratan(['surat-pengantar-magang'], ['nip' => '198001012000011001']);
        $application = $this->magangApplication($student, ['assigned_to' => $tendik->id]);

        return [$student, $tendik, $application];
    }

    public function test_student_sees_only_the_name_of_the_assigned_tendik(): void
    {
        [$student, $tendik, $application] = $this->seedMagang();

        $response = $this->actingAs($student, 'sanctum')
            ->getJson("/api/mahasiswa/surat-pengantar-magang/{$application->id}")
            ->assertOk();

        $this->assertSame(
            ['id' => $tendik->id, 'name' => $tendik->name],
            $response->json('application.assigned_tendik'),
        );
        $this->assertStringNotContainsString($tendik->email, $response->getContent());
        $this->assertStringNotContainsString('198001012000011001', $response->getContent());
    }

    public function test_student_still_receives_their_own_profile_data(): void
    {
        [$student, , $application] = $this->seedMagang();

        $response = $this->actingAs($student, 'sanctum')
            ->getJson("/api/mahasiswa/surat-pengantar-magang/{$application->id}")
            ->assertOk();

        $this->assertSame('081234567890', $response->json('application.mahasiswa_profile.no_hp'));
        $this->assertSame('Jl. Rumah Asal 1', $response->json('application.mahasiswa_profile.alamat_asal'));
        $this->assertSame($student->email, $response->json('application.user.email'));
    }

    public function test_reviewer_gets_contact_data_but_not_private_student_fields(): void
    {
        [$student, $tendik, $application] = $this->seedMagang();

        $response = $this->actingAs($tendik, 'sanctum')
            ->getJson("/api/tendik/surat-pengantar-magang/{$application->id}")
            ->assertOk();

        // Still shown on the review page.
        $this->assertSame('081234567890', $response->json('application.mahasiswa_profile.no_hp'));
        $this->assertNotEmpty($response->json('application.mahasiswa_profile.nim'));
        $this->assertSame($student->name, $response->json('application.user.name'));
        $this->assertSame($student->email, $response->json('application.user.email'));
        $this->assertNotNull($response->json('application.user.study_program.name'));

        // Not needed by reviewers.
        $body = $response->getContent();
        foreach (['Jl. Rumah Asal 1', 'Kos Pogung 2', 'profiles/fotos/student.jpg', 'profiles/signatures/student.png'] as $private) {
            $this->assertStringNotContainsString($private, $body);
        }
        $profile = $response->json('application.mahasiswa_profile');
        foreach (['alamat_asal', 'alamat_domisili', 'pas_foto_path', 'tanda_tangan_path', 'import_batch_id', 'data_source'] as $field) {
            $this->assertArrayNotHasKey($field, $profile);
        }
        $this->assertSame(['id', 'name'], array_keys($response->json('application.assigned_tendik')));
    }
}
