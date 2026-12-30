<?php

namespace Tests\Feature\Workflow;

use App\Models\SuratTugasApplication;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * `kegiatan` accepts 1000 characters in the request rules, so the column has to
 * hold 1000 as well. SQLite does not enforce varchar lengths, which is why the
 * declared column type is not enough to catch a mismatch there; on PostgreSQL
 * the type is asserted too.
 */
class SuratTugasKegiatanLengthTest extends TestCase
{
    use RefreshDatabase;
    use WorkflowTestHelpers;

    public function test_draft_stores_a_1000_character_kegiatan(): void
    {
        [$student] = $this->completeMahasiswa();
        $kegiatan = str_repeat('a', 1000);

        $this->actingAs($student, 'sanctum')
            ->postJson('/api/mahasiswa/surat-tugas/draft', ['kegiatan' => $kegiatan])
            ->assertOk();

        $this->assertSame($kegiatan, SuratTugasApplication::where('user_id', $student->id)->value('kegiatan'));

        if (Schema::getConnection()->getDriverName() === 'pgsql') {
            $this->assertSame('character varying(1000)', Schema::getColumnType('surat_tugas_applications', 'kegiatan', true));
        }
    }

    public function test_draft_rejects_a_1001_character_kegiatan_with_a_validation_error(): void
    {
        [$student] = $this->completeMahasiswa();

        $this->actingAs($student, 'sanctum')
            ->postJson('/api/mahasiswa/surat-tugas/draft', ['kegiatan' => str_repeat('a', 1001)])
            ->assertStatus(422)
            ->assertJsonStructure(['errors' => ['kegiatan']]);
    }

    public function test_kegiatan_column_stays_nullable(): void
    {
        $column = collect(Schema::getColumns('surat_tugas_applications'))->firstWhere('name', 'kegiatan');

        $this->assertTrue($column['nullable']);
    }
}
