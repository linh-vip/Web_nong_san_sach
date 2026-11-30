<?php

namespace Tests\Feature;

use App\Models\NguoiDung;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

class SubscriptionPackageAdminTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Artisan::call('migrate:fresh', ['--seed' => true]);
    }

    public function test_admin_pause_status_is_mapped_to_the_database_enum(): void
    {
        $admin = NguoiDung::query()->findOrFail(1);

        $this->actingAs($admin, 'sanctum')
            ->patchJson('/api/admin/subscriptions/1/status', ['Trang_thai' => 'Tam_dung'])
            ->assertOk()
            ->assertJsonPath('data.status', 'Tam_dung');

        $this->assertDatabaseHas('goi_dinh_ky', [
            'Ma_goi' => 1,
            'Trang_thai' => 'Tam_ngung',
        ]);
    }
}
