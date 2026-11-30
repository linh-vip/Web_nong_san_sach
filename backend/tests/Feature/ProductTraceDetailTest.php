<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ProductTraceDetailTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Artisan::call('migrate:fresh', ['--seed' => true]);
        $this->travelTo('2026-11-14 12:00:00');
    }

    public function test_product_detail_lists_qr_batches_in_fefo_order_with_batch_specific_logs(): void
    {
        DB::table('nhat_ky_canh_tac')->insert([
            'Ma_nhat_ky' => 100,
            'Ma_lo_canh_tac' => 1,
            'Ma_nhan_vien' => 3,
            'Loai_hoat_dong' => 'Tuoi_tieu',
            'Thoi_gian_thuc_hien' => '2026-11-12 08:00:00',
            'Noi_dung' => 'Tưới tiêu bổ sung trước lần thu hoạch tiếp theo.',
        ]);

        $this->getJson('/api/products/1')
            ->assertOk()
            ->assertJsonPath('data.default_trace_batch_id', 1)
            ->assertJsonPath('data.trace_batches.0.batch_id', 1)
            ->assertJsonPath('data.trace_batches.0.qr_code', 'QR-LH20261110-A01')
            ->assertJsonPath('data.trace_batches.1.batch_id', 2)
            ->assertJsonPath('data.trace_batches.1.qr_code', 'QR-LH20261113-A01B')
            ->assertJsonCount(4, 'data.trace_batches.0.cultivation_logs')
            ->assertJsonCount(5, 'data.trace_batches.1.cultivation_logs')
            ->assertJsonCount(4, 'data.cultivation_logs');
    }

    public function test_product_detail_hides_qr_and_logs_when_all_batches_are_expired(): void
    {
        DB::table('lo_hang')
            ->whereIn('Ma_lo_hang', [1, 2])
            ->update(['Han_su_dung' => '2026-11-13']);

        $this->getJson('/api/products/1')
            ->assertOk()
            ->assertJsonPath('data.trace_qr_code', null)
            ->assertJsonPath('data.trace_batch', null)
            ->assertJsonCount(0, 'data.trace_batches')
            ->assertJsonCount(0, 'data.cultivation_logs');
    }
}
