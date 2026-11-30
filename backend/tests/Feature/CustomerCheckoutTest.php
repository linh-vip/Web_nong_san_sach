<?php

namespace Tests\Feature;

use App\Exceptions\GoongRequestLimitExceededException;
use App\Models\DiaChiGiaoHang;
use App\Models\GioHang;
use App\Models\NguoiDung;
use App\Models\NongTrai;
use App\Services\GoongGeocodingService;
use App\Services\ShippingDistanceService;
use Carbon\Carbon;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

class CustomerCheckoutTest extends TestCase
{
    private bool $goongUnavailable = false;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-11-16 12:00:00');
        Artisan::call('migrate:fresh', ['--seed' => true]);
        config([
            'services.goong.api_key' => 'test-goong-key',
            'services.shipping.price_per_km' => 2000,
            'services.apipay.access_key' => 'test-access-key',
            'services.apipay.secret_key' => 'test-secret-key',
            'services.apipay.bank_public_id' => 'test-bank',
            'services.apipay.webhook_secret' => 'checkout-test-webhook-secret',
            'services.apipay.webhook_url' => 'https://example.test/api/webhooks/apipay',
        ]);
        Http::fake(function ($request) {
            if (str_contains($request->url(), 'rsapi.goong.io')) {
                if (str_contains($request->url(), 'Geocode')) {
                    return Http::response([
                        'results' => [[
                            'geometry' => [
                                'location' => [
                                    'lat' => 10.8231,
                                    'lng' => 106.6297,
                                ],
                            ],
                        ]],
                    ]);
                }

                if ($this->goongUnavailable) {
                    return Http::response([], 503);
                }

                return Http::response([
                    'rows' => [[
                        'elements' => [[
                            'status' => 'OK',
                            'distance' => ['value' => 12500],
                        ]],
                    ]],
                ]);
            }

            if (str_contains($request->url(), 'app.apipay.vn/v1/client')) {
                return Http::response([
                    'data' => [
                        'publicId' => 'payment-request-test-1',
                        'payUrl' => 'https://pay.apipay.vn/test',
                        'qrUrl' => 'https://app.apipay.vn/qr/test',
                        'status' => 'ACTIVE',
                        'expiresAt' => '2026-11-18T22:00:00+07:00',
                    ],
                ]);
            }

            return Http::response([], 404);
        });
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_customer_can_place_cod_order_but_cannot_select_or_start_apipay(): void
    {
        $customer = NguoiDung::query()->findOrFail(5);
        GioHang::query()
            ->where('Ma_nguoi_dung', 5)
            ->firstOrFail()
            ->chiTiets()
            ->delete();

        $this->actingAs($customer, 'sanctum')
            ->postJson('/api/customer/cart/items', [
                'product_id' => 1,
                'quantity' => 2,
            ])
            ->assertOk();

        $this->actingAs($customer, 'sanctum')
            ->getJson('/api/customer/addresses')
            ->assertOk()
            ->assertJsonCount(2, 'data');

        $quote = $this->actingAs($customer, 'sanctum')
            ->postJson('/api/customer/checkout/quote', ['address_id' => 1])
            ->assertOk()
            ->assertJsonPath('data.subtotal', 70000)
            ->assertJsonPath('data.distance_km', 12.5)
            ->assertJsonPath('data.shipping_fee', 25000)
            ->assertJsonPath('data.total', 95000);

        $this->assertSame(1, count($quote->json('data.items')));
        $eligibleBatches = DB::table('lo_hang as batch')
            ->join('lo_canh_tac as plot', 'plot.Ma_lo_canh_tac', '=', 'batch.Ma_lo_canh_tac')
            ->where('plot.Ma_san_pham', 1)
            ->whereIn('batch.Trang_thai', ['Con_hang', 'Sap_het_han'])
            ->where('batch.So_luong_con_lai', '>', 0)
            ->whereDate('batch.Han_su_dung', '>=', now()->toDateString())
            ->orderBy('batch.Han_su_dung')
            ->orderBy('batch.Ma_lo_hang')
            ->get(['batch.Ma_lo_hang', 'batch.So_luong_con_lai']);
        $expectedAllocations = [];
        $quantityToAllocate = 2.0;
        foreach ($eligibleBatches as $batch) {
            $allocated = min((float) $batch->So_luong_con_lai, $quantityToAllocate);
            $expectedAllocations[] = [(int) $batch->Ma_lo_hang, $allocated];
            $quantityToAllocate = round($quantityToAllocate - $allocated, 2);
            if ($quantityToAllocate <= 0) {
                break;
            }
        }

        $this->actingAs($customer, 'sanctum')
            ->postJson('/api/customer/checkout/orders', [
                'address_id' => 1,
                'payment_method' => 'ApiPay',
                'note' => 'Gọi trước khi giao',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['payment_method']);

        $created = $this->actingAs($customer, 'sanctum')
            ->postJson('/api/customer/checkout/orders', [
                'address_id' => 1,
                'note' => 'Gọi trước khi giao',
            ])
            ->assertCreated()
            ->assertJsonPath('data.status', 'Cho_xac_nhan')
            ->assertJsonPath('data.subtotal', 70000)
            ->assertJsonPath('data.distance_km', 12.5)
            ->assertJsonPath('data.shipping_fee', 25000)
            ->assertJsonPath('data.total', 95000);

        $orderId = $created->json('data.order_id');
        $this->assertDatabaseHas('don_hang', [
            'Ma_don_hang' => $orderId,
            'Ma_nguoi_dung' => 5,
            'Ma_dia_chi' => 1,
            'Loai_don' => 'Mua_le',
            'Trang_thai' => 'Cho_xac_nhan',
            'Tong_tien' => 95000,
            'Ghi_chu' => 'Gọi trước khi giao',
        ]);
        $this->assertDatabaseHas('chi_tiet_don_hang', [
            'Ma_don_hang' => $orderId,
            'Ma_san_pham' => 1,
            'So_luong' => 2,
            'Don_gia' => 35000,
            'Thanh_tien' => 70000,
        ]);
        $actualAllocations = DB::table('phan_bo_lo_hang as allocation')
            ->join('chi_tiet_don_hang as detail', 'detail.Ma_ct_don_hang', '=', 'allocation.Ma_ct_don_hang')
            ->where('detail.Ma_don_hang', $orderId)
            ->orderBy('allocation.Ma_phan_bo')
            ->get(['allocation.Ma_lo_hang', 'allocation.So_luong_xuat'])
            ->map(fn (object $allocation) => [
                (int) $allocation->Ma_lo_hang,
                (float) $allocation->So_luong_xuat,
            ])
            ->all();
        $this->assertSame(0.0, $quantityToAllocate);
        $this->assertNotEmpty($expectedAllocations);
        $this->assertEquals($expectedAllocations, $actualAllocations);
        foreach ($expectedAllocations as [$batchId, $allocated]) {
            $initialQuantity = (float) $eligibleBatches
                ->firstWhere('Ma_lo_hang', $batchId)
                ->So_luong_con_lai;
            $this->assertEquals(
                round($initialQuantity - $allocated, 2),
                (float) DB::table('lo_hang')->where('Ma_lo_hang', $batchId)->value('So_luong_con_lai')
            );
        }
        $this->assertDatabaseMissing('chi_tiet_gio_hang', ['Ma_gio_hang' => 1]);

        $this->actingAs($customer, 'sanctum')
            ->postJson('/api/customer/checkout', [
                'order_id' => $orderId,
                'bank_public_id' => 'attacker-controlled-bank',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['order_id']);

        $this->assertDatabaseHas('don_hang', [
            'Ma_don_hang' => $orderId,
            'Trang_thai' => 'Cho_xac_nhan',
        ]);
        $this->assertDatabaseHas('thanh_toan', [
            'Ma_don_hang' => $orderId,
            'Phuong_thuc' => 'COD',
            'Trang_thai' => 'Khoi_tao',
        ]);
        $this->assertDatabaseMissing('thanh_toan', [
            'Ma_don_hang' => $orderId,
            'Phuong_thuc' => 'ApiPay',
        ]);
        Http::assertNotSent(fn (ClientRequest $request): bool => str_contains(
            $request->url(),
            'app.apipay.vn'
        ));
        $this->actingAs($customer, 'sanctum')
            ->getJson("/api/customer/checkout/orders/{$orderId}")
            ->assertOk()
            ->assertJsonPath('data.status', 'Cho_xac_nhan');
    }

    public function test_customer_cannot_order_to_another_users_address_or_order_an_empty_cart(): void
    {
        $customer = NguoiDung::query()->findOrFail(5);
        GioHang::query()
            ->where('Ma_nguoi_dung', 5)
            ->firstOrFail()
            ->chiTiets()
            ->delete();

        $this->actingAs($customer, 'sanctum')
            ->postJson('/api/customer/checkout/orders', ['address_id' => 3])
            ->assertNotFound();

        $this->actingAs($customer, 'sanctum')
            ->postJson('/api/customer/checkout/orders', ['address_id' => 1])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['cart']);
    }

    public function test_new_and_legacy_delivery_addresses_use_geocoded_coordinates(): void
    {
        $customer = NguoiDung::query()->findOrFail(5);

        $created = $this->actingAs($customer, 'sanctum')
            ->postJson('/api/customer/addresses', [
                'recipient_name' => 'Nguyễn Minh An',
                'phone' => '0912345678',
                'detail_address' => '80/10B tổ 11 ấp 5',
                'ward' => 'Xã Bà Điểm',
                'province' => 'Thành phố Hồ Chí Minh',
            ])
            ->assertOk();
        $newAddressId = $created->json('data.id');

        $this->assertDatabaseHas('dia_chi_giao_hang', [
            'Ma_dia_chi' => $newAddressId,
            'Vi_do' => 10.8231,
            'Kinh_do' => 106.6297,
        ]);

        $legacyAddress = DiaChiGiaoHang::query()->findOrFail(1);
        $this->assertSame(10.78254, (float) $legacyAddress->Vi_do);
        $this->assertSame(106.69342, (float) $legacyAddress->Kinh_do);

        GioHang::query()
            ->where('Ma_nguoi_dung', $customer->Ma_nguoi_dung)
            ->firstOrFail()
            ->chiTiets()
            ->delete();
        $this->actingAs($customer, 'sanctum')
            ->postJson('/api/customer/cart/items', [
                'product_id' => 1,
                'quantity' => 1,
            ])
            ->assertOk();

        $this->actingAs($customer, 'sanctum')
            ->postJson('/api/customer/checkout/quote', ['address_id' => 1])
            ->assertOk()
            ->assertJsonPath('data.distance_km', 12.5);

        $this->assertDatabaseHas('dia_chi_giao_hang', [
            'Ma_dia_chi' => 1,
            'Vi_do' => 10.8231,
            'Kinh_do' => 106.6297,
        ]);

        $this->actingAs($customer, 'sanctum')
            ->putJson("/api/customer/addresses/{$newAddressId}", [
                'recipient_name' => 'Nguyễn Minh An',
                'phone' => '0912345678',
                'detail_address' => '12 Nguyễn Trãi',
                'ward' => 'Phường Bến Thành',
                'province' => 'Thành phố Hồ Chí Minh',
            ])
            ->assertOk();

        $this->assertDatabaseHas('dia_chi_giao_hang', [
            'Ma_dia_chi' => $newAddressId,
            'Dia_chi_chi_tiet' => '12 Nguyễn Trãi',
            'Vi_do' => 10.8231,
            'Kinh_do' => 106.6297,
        ]);
    }

    public function test_apipay_checkout_is_disabled_even_when_configured(): void
    {
        $customer = NguoiDung::query()->findOrFail(5);
        GioHang::query()
            ->where('Ma_nguoi_dung', 5)
            ->firstOrFail()
            ->chiTiets()
            ->delete();

        $this->actingAs($customer, 'sanctum')
            ->postJson('/api/customer/cart/items', [
                'product_id' => 1,
                'quantity' => 2,
            ])
            ->assertOk();

        $created = $this->actingAs($customer, 'sanctum')
            ->postJson('/api/customer/checkout/orders', ['address_id' => 1])
            ->assertCreated();
        $orderId = $created->json('data.order_id');

        config([
            'services.apipay.webhook_secret' => '',
            'services.apipay.webhook_url' => '',
        ]);

        $this->actingAs($customer, 'sanctum')
            ->getJson('/api/customer/checkout/options')
            ->assertOk()
            ->assertJsonPath('data.enabled', false)
            ->assertJsonPath('data.ready', false);

        $this->actingAs($customer, 'sanctum')
            ->postJson('/api/customer/checkout', ['order_id' => $orderId])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['order_id']);

        $this->assertDatabaseMissing('thanh_toan', [
            'Ma_don_hang' => $orderId,
            'Phuong_thuc' => 'ApiPay',
        ]);
        Http::assertNotSent(fn (ClientRequest $request): bool => str_contains(
            $request->url(),
            'app.apipay.vn'
        ));
    }

    public function test_system_shipping_rate_overrides_the_environment_fallback(): void
    {
        DB::table('cau_hinh_he_thong')->insert([
            'Khoa' => 'don_gia_ship_km',
            'Gia_tri' => '2500',
        ]);

        $estimate = app(ShippingDistanceService::class)
            ->estimate(DiaChiGiaoHang::query()->findOrFail(1));

        $this->assertSame(2500.0, $estimate['price_per_km']);
        $this->assertSame(31250, $estimate['shipping_fee']);
    }

    public function test_shipping_uses_the_configured_cao_thang_origin_coordinates(): void
    {
        config([
            'services.shipping.origin_name' => 'Nhà C – Trường Cao đẳng Kỹ thuật Cao Thắng',
            'services.shipping.origin_latitude' => 10.771687,
            'services.shipping.origin_longitude' => 106.701978,
        ]);

        $estimate = app(ShippingDistanceService::class)
            ->estimate(DiaChiGiaoHang::query()->findOrFail(1));

        $this->assertSame('Nhà C – Trường Cao đẳng Kỹ thuật Cao Thắng', $estimate['origin_name']);
        Http::assertSent(function (ClientRequest $request): bool {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

            return $request->method() === 'GET'
                && ($query['origins'] ?? null) === '10.771687,106.701978';
        });
    }

    public function test_goong_requests_are_limited_to_five_per_customer_per_day_across_services(): void
    {
        $customerId = 5;
        $otherCustomerId = 6;
        $testDate = Carbon::now()->toDateString();
        RateLimiter::clear("goong:customer:{$customerId}:{$testDate}");
        RateLimiter::clear("goong:customer:{$otherCustomerId}:{$testDate}");

        $geocoder = app(GoongGeocodingService::class);
        $shipping = app(ShippingDistanceService::class);
        $address = DiaChiGiaoHang::query()->findOrFail(1);

        for ($request = 0; $request < 3; $request++) {
            $geocoder->geocode('12 Nguyen Trai, Ho Chi Minh City', $customerId);
        }

        for ($request = 0; $request < 2; $request++) {
            $shipping->estimate($address, $customerId);
        }

        try {
            $geocoder->geocode('12 Nguyen Trai, Ho Chi Minh City', $customerId);
            $this->fail('The sixth Goong request should be rate limited.');
        } catch (GoongRequestLimitExceededException $exception) {
            $this->assertSame(429, $exception->getStatusCode());
            $this->assertStringContainsString('5 lượt gọi Goong Maps', $exception->getMessage());
        }

        Http::assertSentCount(5);
        $this->actingAs(NguoiDung::query()->findOrFail($customerId), 'sanctum')
            ->postJson('/api/customer/checkout/quote', ['address_id' => 1])
            ->assertStatus(429)
            ->assertJsonPath(
                'message',
                'Bạn đã sử dụng hết 5 lượt gọi Goong Maps hôm nay. Vui lòng thử lại vào ngày mai.'
            );
        Http::assertSentCount(5);

        $geocoder->geocode('12 Nguyen Trai, Ho Chi Minh City', $otherCustomerId);
        Http::assertSentCount(6);

        Carbon::setTestNow('2026-11-17 00:01:00');
        $geocoder->geocode('12 Nguyen Trai, Ho Chi Minh City', $customerId);
        Http::assertSentCount(7);
    }

    public function test_customer_can_place_a_cod_order_with_a_pending_cash_payment(): void
    {
        $customer = NguoiDung::query()->findOrFail(5);
        GioHang::query()
            ->where('Ma_nguoi_dung', 5)
            ->firstOrFail()
            ->chiTiets()
            ->delete();

        $this->actingAs($customer, 'sanctum')
            ->postJson('/api/customer/cart/items', [
                'product_id' => 1,
                'quantity' => 1,
            ])
            ->assertOk();

        $response = $this->actingAs($customer, 'sanctum')
            ->postJson('/api/customer/checkout/orders', [
                'address_id' => 1,
                'payment_method' => 'COD',
            ])
            ->assertCreated()
            ->assertJsonPath('data.status', 'Cho_xac_nhan');

        $orderId = $response->json('data.order_id');
        $this->assertDatabaseHas('thanh_toan', [
            'Ma_don_hang' => $orderId,
            'Phuong_thuc' => 'COD',
            'Trang_thai' => 'Khoi_tao',
        ]);
        $this->assertDatabaseMissing('thanh_toan', [
            'Ma_don_hang' => $orderId,
            'Phuong_thuc' => 'ApiPay',
        ]);
        $this->assertDatabaseMissing('chi_tiet_gio_hang', ['Ma_gio_hang' => 1]);
    }

    public function test_flash_sale_quota_is_reserved_on_order_and_restored_when_order_is_cancelled(): void
    {
        $productId = 1;
        $plotId = DB::table('lo_canh_tac')->where('Ma_san_pham', $productId)->value('Ma_lo_canh_tac');
        $saleStaffId = NguoiDung::query()->where('Ma_vai_tro', 2)->value('Ma_nguoi_dung');
        $productPrice = (float) DB::table('san_pham')->where('Ma_san_pham', $productId)->value('Gia_ban');
        $this->assertNotNull($plotId);
        $this->assertNotNull($saleStaffId);

        DB::table('lo_hang')->insert([
            'Ma_lo_canh_tac' => $plotId,
            'Ma_nhan_vien_phu_trach' => $saleStaffId,
            'Ngay_thu_hoach' => now()->subDays(2)->toDateString(),
            'Han_su_dung' => now()->addDay()->toDateString(),
            'So_luong_thu_hoach' => 5,
            'So_luong_con_lai' => 5,
            'Trang_thai' => 'Con_hang',
        ]);
        $saleBatchId = DB::table('lo_hang')->insertGetId([
            'Ma_lo_canh_tac' => $plotId,
            'Ma_nhan_vien_phu_trach' => $saleStaffId,
            'Ngay_thu_hoach' => now()->subDays(2)->toDateString(),
            'Han_su_dung' => now()->addDays(2)->toDateString(),
            'So_luong_thu_hoach' => 2,
            'So_luong_con_lai' => 2,
            'Trang_thai' => 'Con_hang',
        ], 'Ma_lo_hang');

        $campaignId = DB::table('chuong_trinh_flash_sale')->insertGetId([
            'Ma_sales_tao' => 2,
            'Ten_chuong_trinh' => 'Quota kiểm thử',
            'Thoi_gian_bat_dau' => now()->subMinute(),
            'Thoi_gian_ket_thuc' => now()->addHour(),
            'Trang_thai' => 'Dang_dien_ra',
        ], 'Ma_flash_sale');
        $flashSaleItemId = DB::table('chi_tiet_flash_sale')->insertGetId([
            'Ma_flash_sale' => $campaignId,
            'Ma_lo_hang' => $saleBatchId,
            'Gia_giam' => $productPrice * 0.8,
            'So_luong_gioi_han' => 1,
            'So_luong_da_ban' => 0,
        ], 'Ma_ct_flash_sale');

        $customer = NguoiDung::query()->findOrFail(5);
        GioHang::query()->where('Ma_nguoi_dung', 5)->firstOrFail()->chiTiets()->delete();
        $this->actingAs($customer, 'sanctum')
            ->postJson('/api/customer/cart/items', [
                'product_id' => $productId,
                'quantity' => 1,
            ])
            ->assertOk();

        $flashSaleQuote = $this->actingAs($customer, 'sanctum')
            ->postJson('/api/customer/checkout/quote', ['address_id' => 1])
            ->assertOk();
        $this->assertEquals($productPrice * 0.8, $flashSaleQuote->json('data.items.0.unit_price'));

        $created = $this->actingAs($customer, 'sanctum')
            ->postJson('/api/customer/checkout/orders', [
                'address_id' => 1,
                'payment_method' => 'COD',
            ])
            ->assertCreated();
        $orderId = $created->json('data.order_id');

        $this->assertDatabaseHas('chi_tiet_flash_sale', [
            'Ma_ct_flash_sale' => $flashSaleItemId,
            'So_luong_da_ban' => 1,
        ]);
        $this->assertDatabaseHas('chi_tiet_don_hang', [
            'Ma_don_hang' => $orderId,
            'Ma_ct_flash_sale' => $flashSaleItemId,
        ]);
        $this->assertDatabaseHas('phan_bo_lo_hang', [
            'Ma_lo_hang' => $saleBatchId,
            'So_luong_xuat' => 1,
        ]);
        $this->assertSame(
            1.0,
            (float) DB::table('lo_hang')->where('Ma_lo_hang', $saleBatchId)->value('So_luong_con_lai')
        );

        $this->actingAs($customer, 'sanctum')
            ->postJson("/api/customer/checkout/orders/{$orderId}/cancel")
            ->assertOk();

        $this->assertDatabaseHas('chi_tiet_flash_sale', [
            'Ma_ct_flash_sale' => $flashSaleItemId,
            'So_luong_da_ban' => 0,
        ]);
        $this->assertSame(
            2.0,
            (float) DB::table('lo_hang')->where('Ma_lo_hang', $saleBatchId)->value('So_luong_con_lai')
        );
    }

    public function test_expired_apipay_order_restores_reserved_stock_and_flash_sale_quota(): void
    {
        $quantity = 0.5;
        $orderId = DB::table('don_hang')->insertGetId([
            'Ma_nguoi_dung' => 5,
            'Ma_dia_chi' => 1,
            'Loai_don' => 'Mua_le',
            'Ngay_dat' => now()->subHour(),
            'Tien_hang' => 12500,
            'Tong_tien' => 12500,
            'Trang_thai' => 'Cho_thanh_toan',
            'created_at' => now()->subHour(),
            'updated_at' => now()->subHour(),
        ], 'Ma_don_hang');
        $detailId = DB::table('chi_tiet_don_hang')->insertGetId([
            'Ma_don_hang' => $orderId,
            'Ma_san_pham' => 1,
            'Ma_ct_flash_sale' => 1,
            'So_luong' => $quantity,
            'Don_gia' => 25000,
            'Thanh_tien' => 12500,
            'created_at' => now()->subHour(),
            'updated_at' => now()->subHour(),
        ], 'Ma_ct_don_hang');
        DB::table('phan_bo_lo_hang')->insert([
            'Ma_ct_don_hang' => $detailId,
            'Ma_lo_hang' => 1,
            'So_luong_xuat' => $quantity,
            'Ngay_xuat_kho' => now()->subHour(),
            'created_at' => now()->subHour(),
            'updated_at' => now()->subHour(),
        ]);
        DB::table('lo_hang')->where('Ma_lo_hang', 1)->decrement('So_luong_con_lai', $quantity);
        DB::table('chi_tiet_flash_sale')->where('Ma_ct_flash_sale', 1)->update([
            'So_luong_da_ban' => 2.5,
        ]);
        DB::table('thanh_toan')->insert([
            'Ma_don_hang' => $orderId,
            'Phuong_thuc' => 'ApiPay',
            'So_tien' => 12500,
            'Trang_thai' => 'Khoi_tao',
        ]);

        Artisan::call('orders:expire-pending-payments');

        $this->assertDatabaseHas('don_hang', [
            'Ma_don_hang' => $orderId,
            'Trang_thai' => 'Da_huy',
        ]);
        $this->assertDatabaseHas('thanh_toan', [
            'Ma_don_hang' => $orderId,
            'Trang_thai' => 'That_bai',
        ]);
        $this->assertSame(
            95.0,
            (float) DB::table('lo_hang')->where('Ma_lo_hang', 1)->value('So_luong_con_lai')
        );
        $this->assertSame(
            2.0,
            (float) DB::table('chi_tiet_flash_sale')->where('Ma_ct_flash_sale', 1)->value('So_luong_da_ban')
        );
    }

    public function test_shipping_distance_falls_back_when_goong_is_unconfigured_or_unavailable(): void
    {
        $address = DiaChiGiaoHang::query()->findOrFail(1);
        config(['services.goong.api_key' => '']);

        $fallback = app(ShippingDistanceService::class)->estimate($address);
        $this->assertGreaterThan(1, $fallback['distance_km']);
        $this->assertSame(
            (int) round($fallback['distance_km'] * $fallback['price_per_km']),
            $fallback['shipping_fee']
        );

        config([
            'services.goong.api_key' => 'test-goong-key',
            'services.goong.distance_matrix_url' => 'https://rsapi.goong.io/DistanceMatrix',
        ]);
        $this->goongUnavailable = true;
        $address->refresh();
        $farm = NongTrai::query()->firstOrFail();
        $this->assertIsNumeric($farm->Vi_do);
        $this->assertIsNumeric($farm->Kinh_do);
        $this->assertIsNumeric($address->Vi_do);
        $this->assertIsNumeric($address->Kinh_do);
        $this->assertIsNumeric(DiaChiGiaoHang::query()->findOrFail(1)->Vi_do);
        $failedRequestFallback = app(ShippingDistanceService::class)->estimate($address);
        $this->assertSame($fallback['distance_km'], $failedRequestFallback['distance_km']);
        $this->assertSame($fallback['shipping_fee'], $failedRequestFallback['shipping_fee']);

        $address->Vi_do = null;
        $address->Kinh_do = null;
        config(['services.goong.api_key' => '']);
        $missingCoordinatesFallback = app(ShippingDistanceService::class)->estimate($address);
        $this->assertSame(12.5, $missingCoordinatesFallback['distance_km']);
    }
}
