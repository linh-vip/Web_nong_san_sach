<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class RefreshFarmProductionDataSeeder extends Seeder
{
    public function run(): void
    {
        if (config('app.env') !== 'local' || DB::connection()->getDatabaseName() !== 'website-nonsan') {
            throw new RuntimeException('Farm data refresh is restricted to the confirmed local website-nonsan database.');
        }

        if (!DB::table('nong_trai')->where('Ma_nong_trai', 1)->exists()) {
            throw new RuntimeException('Farm ID 1 was not found; no data was changed.');
        }

        $productIds = range(1, 13);
        $missingProductIds = array_diff(
            $productIds,
            DB::table('san_pham')->whereIn('Ma_san_pham', $productIds)->pluck('Ma_san_pham')->all()
        );
        if ($missingProductIds !== []) {
            throw new RuntimeException('Required sample product IDs are missing: '.implode(', ', $missingProductIds));
        }

        $staffIds = [3, 4];
        $missingStaffIds = array_diff(
            $staffIds,
            DB::table('nguoi_dung')->whereIn('Ma_nguoi_dung', $staffIds)->pluck('Ma_nguoi_dung')->all()
        );
        if ($missingStaffIds !== []) {
            throw new RuntimeException('Required sample staff IDs are missing: '.implode(', ', $missingStaffIds));
        }

        DB::transaction(function (): void {
            $batchIds = DB::table('lo_hang')->select('Ma_lo_hang');
            if (
                DB::table('phan_bo_lo_hang')->whereIn('Ma_lo_hang', $batchIds)->exists()
                || DB::table('chi_tiet_flash_sale')->whereIn('Ma_lo_hang', $batchIds)->exists()
            ) {
                throw new RuntimeException('Existing batches are referenced by order or flash-sale data; refresh aborted.');
            }

            foreach ([
                'tep_nhat_ky',
                'nhat_ky_canh_tac',
                'bien_dong_kho',
                'ma_qr_truy_xuat',
                'chung_nhan',
                'lo_hang',
                'lo_canh_tac',
                'mua_vu',
                'ket_qua_kiem_dinh',
                'hinh_anh_nong_trai',
            ] as $table) {
                DB::table($table)->delete();
            }

            DB::table('hinh_anh_nong_trai')->insert([
                ['Ma_hinh_anh' => 1, 'Ma_nong_trai' => 1, 'Duong_dan' => '/uploads/farms/cuchi_nhamang_01.jpg', 'Mo_ta' => 'Khu nhà màng trồng rau hữu cơ', 'Thu_tu' => 1],
                ['Ma_hinh_anh' => 2, 'Ma_nong_trai' => 1, 'Duong_dan' => '/uploads/farms/cuchi_soche_02.jpg', 'Mo_ta' => 'Khu vực sơ chế và đóng gói nông sản', 'Thu_tu' => 2],
                ['Ma_hinh_anh' => 3, 'Ma_nong_trai' => 1, 'Duong_dan' => '/uploads/farms/cuchi_vuon_03.jpg', 'Mo_ta' => 'Toàn cảnh khu vườn canh tác', 'Thu_tu' => 3],
            ]);

            DB::table('ket_qua_kiem_dinh')->insert([
                ['Ma_kiem_dinh' => 1, 'Ma_nong_trai' => 1, 'Loai_mau' => 'Dat', 'Ngay_kiem_dinh' => '2026-10-01', 'Ket_qua' => 'Đạt chuẩn kiểm định đất trồng', 'Tep_scan' => '/uploads/labs/kiem_dinh_dat_q4_2026.pdf', 'Ghi_chu' => 'Mẫu đất định kỳ'],
                ['Ma_kiem_dinh' => 2, 'Ma_nong_trai' => 1, 'Loai_mau' => 'Nuoc', 'Ngay_kiem_dinh' => '2026-10-01', 'Ket_qua' => 'Đạt chuẩn kiểm định nước tưới', 'Tep_scan' => '/uploads/labs/kiem_dinh_nuoc_q4_2026.pdf', 'Ghi_chu' => 'Mẫu nước tưới đã qua xử lý'],
            ]);

            DB::table('mua_vu')->insert([
                ['Ma_mua_vu' => 1, 'Ma_nong_trai' => 1, 'Ten_mua_vu' => 'Vụ Thu Đông 2026 - Nhà màng A', 'Ngay_bat_dau' => '2026-09-15', 'Ngay_ket_thuc' => '2026-12-30', 'Trang_thai' => 'Dang_dien_ra'],
                ['Ma_mua_vu' => 2, 'Ma_nong_trai' => 1, 'Ten_mua_vu' => 'Vụ Đông Xuân 2026 - Khu vườn B', 'Ngay_bat_dau' => '2026-10-15', 'Ngay_ket_thuc' => '2027-02-15', 'Trang_thai' => 'Dang_dien_ra'],
            ]);

            $plotProducts = [
                1 => 1, 2 => 2, 3 => 3, 4 => 4, 5 => 5, 6 => 6, 7 => 7,
                8 => 8, 9 => 9, 10 => 10, 11 => 11, 12 => 12, 13 => 13,
            ];
            $plots = [];
            foreach ($plotProducts as $plotId => $productId) {
                $plots[] = [
                    'Ma_lo_canh_tac' => $plotId,
                    'Ma_mua_vu' => $plotId <= 4 ? 1 : 2,
                    'Ma_san_pham' => $productId,
                    'Ten_lo' => sprintf('Lô %s - %s', str_pad((string) $plotId, 2, '0', STR_PAD_LEFT), DB::table('san_pham')->where('Ma_san_pham', $productId)->value('Ten_san_pham')),
                    'Dien_tich' => 500 + ($plotId * 100),
                    'Ngay_gieo_trong' => '2026-10-'.str_pad((string) min(10 + $plotId, 28), 2, '0', STR_PAD_LEFT),
                    'Trang_thai' => 'Da_thu_hoach',
                ];
            }
            DB::table('lo_canh_tac')->insert($plots);

            DB::table('nhat_ky_canh_tac')->insert([
                ['Ma_nhat_ky' => 1, 'Ma_lo_canh_tac' => 1, 'Ma_nhan_vien' => 3, 'Loai_hoat_dong' => 'Gieo_hat', 'Thoi_gian_thuc_hien' => '2026-10-01 07:30:00', 'Noi_dung' => 'Gieo hạt giống vào khay ươm đã xử lý vi sinh.'],
                ['Ma_nhat_ky' => 2, 'Ma_lo_canh_tac' => 1, 'Ma_nhan_vien' => 3, 'Loai_hoat_dong' => 'Bon_phan', 'Thoi_gian_thuc_hien' => '2026-10-15 08:00:00', 'Noi_dung' => 'Bón phân hữu cơ và kiểm tra độ ẩm đất.'],
                ['Ma_nhat_ky' => 3, 'Ma_lo_canh_tac' => 2, 'Ma_nhan_vien' => 4, 'Loai_hoat_dong' => 'Tuoi_tieu', 'Thoi_gian_thuc_hien' => '2026-10-18 06:30:00', 'Noi_dung' => 'Tưới nhỏ giọt bằng nguồn nước đã kiểm định.'],
                ['Ma_nhat_ky' => 4, 'Ma_lo_canh_tac' => 2, 'Ma_nhan_vien' => 4, 'Loai_hoat_dong' => 'Thu_hoach', 'Thoi_gian_thuc_hien' => '2026-11-11 06:00:00', 'Noi_dung' => 'Thu hoạch đợt đầu và phân loại tại vườn.'],
                ['Ma_nhat_ky' => 5, 'Ma_lo_canh_tac' => 3, 'Ma_nhan_vien' => 3, 'Loai_hoat_dong' => 'Bon_phan', 'Thoi_gian_thuc_hien' => '2026-10-20 09:00:00', 'Noi_dung' => 'Bổ sung phân hữu cơ vi sinh cho luống rau.'],
                ['Ma_nhat_ky' => 6, 'Ma_lo_canh_tac' => 4, 'Ma_nhan_vien' => 4, 'Loai_hoat_dong' => 'Thu_hoach', 'Thoi_gian_thuc_hien' => '2026-11-12 05:30:00', 'Noi_dung' => 'Thu hoạch và ghi nhận sản lượng thực tế.'],
            ]);

            DB::table('tep_nhat_ky')->insert([
                ['Ma_tep' => 1, 'Ma_nhat_ky' => 1, 'Loai_tep' => 'Hinh_anh', 'Duong_dan' => '/uploads/logs/lo_01_gieo_hat.jpg', 'Mo_ta' => 'Khay ươm hạt giống'],
                ['Ma_tep' => 2, 'Ma_nhat_ky' => 2, 'Loai_tep' => 'Hinh_anh', 'Duong_dan' => '/uploads/logs/lo_01_bon_phan.jpg', 'Mo_ta' => 'Bón phân hữu cơ'],
                ['Ma_tep' => 3, 'Ma_nhat_ky' => 3, 'Loai_tep' => 'Video', 'Duong_dan' => '/uploads/logs/lo_02_tuoi_tieu.mp4', 'Mo_ta' => 'Hệ thống tưới nhỏ giọt'],
                ['Ma_tep' => 4, 'Ma_nhat_ky' => 4, 'Loai_tep' => 'Hinh_anh', 'Duong_dan' => '/uploads/logs/lo_02_thu_hoach.jpg', 'Mo_ta' => 'Nông sản sau thu hoạch'],
            ]);

            $harvestDates = [
                '2026-11-10', '2026-11-13', '2026-11-11', '2026-11-12', '2026-11-15',
                '2026-11-16', '2026-11-16', '2026-11-15', '2026-11-14', '2026-11-14',
                '2026-11-17', '2026-11-16', '2026-11-17',
            ];
            $batches = [];
            $qrCodes = [];
            foreach (array_keys($plotProducts) as $plotId) {
                $harvestDate = $harvestDates[$plotId - 1];
                $batches[] = [
                    'Ma_lo_hang' => $plotId,
                    'Ma_lo_canh_tac' => $plotId,
                    'Ma_nhan_vien_phu_trach' => $plotId % 2 === 0 ? 4 : 3,
                    'Ngay_thu_hoach' => $harvestDate,
                    'Han_su_dung' => date('Y-m-d', strtotime($harvestDate.' +7 days')),
                    'So_luong_thu_hoach' => 80 + ($plotId * 10),
                    'So_luong_con_lai' => 75 + ($plotId * 9),
                    'Trang_thai' => $plotId === 1 ? 'Sap_het_han' : 'Con_hang',
                ];
                $qrCodes[] = [
                    'Ma_qr' => $plotId,
                    'Ma_lo_hang' => $plotId,
                    'Ma_nhan_vien_tao' => $plotId % 2 === 0 ? 4 : 3,
                    'Chuoi_ma_qr' => sprintf('QR-FARM-2026-%03d', $plotId),
                    'Duong_dan_anh_qr' => sprintf('/uploads/qr/farm_batch_%d.png', $plotId),
                    'So_luot_quet' => 5 + ($plotId * 2),
                ];
            }
            DB::table('lo_hang')->insert($batches);
            DB::table('ma_qr_truy_xuat')->insert($qrCodes);

            DB::table('chung_nhan')->insert([
                ['Ma_chung_nhan' => 1, 'Ma_lo_hang' => 1, 'Ma_san_pham' => 1, 'Ten_chung_nhan' => 'Chứng nhận VietGAP trồng trọt', 'To_chuc_cap' => 'Tổ chức chứng nhận mẫu', 'Ngay_cap' => '2026-01-15', 'Ngay_het_han' => '2028-01-15', 'Duong_dan_tep' => '/uploads/certs/vietgap_product_01.pdf'],
                ['Ma_chung_nhan' => 2, 'Ma_lo_hang' => 3, 'Ma_san_pham' => 3, 'Ten_chung_nhan' => 'Chứng nhận quy trình canh tác hữu cơ', 'To_chuc_cap' => 'Tổ chức chứng nhận mẫu', 'Ngay_cap' => '2026-03-10', 'Ngay_het_han' => '2028-03-10', 'Duong_dan_tep' => '/uploads/certs/organic_product_03.pdf'],
                ['Ma_chung_nhan' => 3, 'Ma_lo_hang' => 5, 'Ma_san_pham' => 5, 'Ten_chung_nhan' => 'Chứng nhận VietGAP trồng trọt', 'To_chuc_cap' => 'Tổ chức chứng nhận mẫu', 'Ngay_cap' => '2026-03-10', 'Ngay_het_han' => '2028-03-10', 'Duong_dan_tep' => '/uploads/certs/vietgap_product_05.pdf'],
                ['Ma_chung_nhan' => 4, 'Ma_lo_hang' => 9, 'Ma_san_pham' => 9, 'Ten_chung_nhan' => 'Chứng nhận quy trình canh tác hữu cơ', 'To_chuc_cap' => 'Tổ chức chứng nhận mẫu', 'Ngay_cap' => '2026-02-20', 'Ngay_het_han' => '2027-02-20', 'Duong_dan_tep' => '/uploads/certs/organic_product_09.pdf'],
                ['Ma_chung_nhan' => 5, 'Ma_lo_hang' => null, 'Ma_san_pham' => 13, 'Ten_chung_nhan' => 'Chứng nhận nguồn gốc sản phẩm', 'To_chuc_cap' => 'Tổ chức chứng nhận mẫu', 'Ngay_cap' => '2026-02-20', 'Ngay_het_han' => '2027-02-20', 'Duong_dan_tep' => '/uploads/certs/product_13.pdf'],
            ]);

            DB::table('bien_dong_kho')->insert([
                ['Ma_bien_dong' => 1, 'Ma_lo_hang' => 1, 'Ma_nhan_vien' => 3, 'Loai_bien_dong' => 'Hao_hut', 'So_luong' => 3, 'Ly_do' => 'Loại bỏ phần lá dập trong quá trình sơ chế', 'Ngay_ghi_nhan' => '2026-11-11 09:00:00'],
                ['Ma_bien_dong' => 2, 'Ma_lo_hang' => 4, 'Ma_nhan_vien' => 4, 'Loai_bien_dong' => 'Xuat_huy', 'So_luong' => 2, 'Ly_do' => 'Hủy phần nông sản bị hư hỏng', 'Ngay_ghi_nhan' => '2026-11-13 08:30:00'],
            ]);
        });
    }
}
