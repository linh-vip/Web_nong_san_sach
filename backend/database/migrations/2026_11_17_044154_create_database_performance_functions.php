<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            return;
        }

        // 1. Hàm tính nhanh số dư điểm tích lũy khả dụng của khách hàng
        DB::unprepared('DROP FUNCTION IF EXISTS fn_tong_diem_nguoi_dung');
        DB::unprepared("
            CREATE FUNCTION fn_tong_diem_nguoi_dung(p_ma_nguoi_dung BIGINT UNSIGNED)
            RETURNS INT
            READS SQL DATA
            BEGIN
                DECLARE v_tong_diem INT DEFAULT 0;

                SELECT COALESCE(SUM(So_diem), 0)
                INTO v_tong_diem
                FROM diem_tich_luy
                WHERE Ma_nguoi_dung = p_ma_nguoi_dung;

                RETURN v_tong_diem;
            END
        ");

        // 2. Hàm tính phí giao hàng theo khoảng cách thực tế (km) và đơn giá ship/km
        DB::unprepared('DROP FUNCTION IF EXISTS fn_tinh_phi_van_chuyen');
        DB::unprepared("
            CREATE FUNCTION fn_tinh_phi_van_chuyen(
                p_khoang_cach_km DECIMAL(8,2),
                p_don_gia_km DECIMAL(12,2)
            )
            RETURNS DECIMAL(12,2)
            DETERMINISTIC
            BEGIN
                IF p_khoang_cach_km <= 0 OR p_don_gia_km <= 0 THEN
                    RETURN 0.00;
                END IF;

                RETURN ROUND(p_khoang_cach_km * p_don_gia_km, 0);
            END
        ");
    }

    public function down(): void
    {
        if (! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            return;
        }

        DB::unprepared('DROP FUNCTION IF EXISTS fn_tinh_phi_van_chuyen');
        DB::unprepared('DROP FUNCTION IF EXISTS fn_tong_diem_nguoi_dung');
    }
};