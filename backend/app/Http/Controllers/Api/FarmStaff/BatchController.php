<?php

/*
 * Luồng nhân viên nông trại: quản lý lô thu hoạch, tạo lô từ mốc thu hoạch, sinh QR và ghi nhận hao hụt (CV04.18, CV04.20, CV04.21).
 */

namespace App\Http\Controllers\Api\FarmStaff;

use App\Http\Controllers\Controller;
use App\Http\Requests\FarmStaff\StoreBatchRequest;
use App\Models\BienDongKho;
use App\Models\LoCanhTac;
use App\Models\LoHang;
use App\Models\MaQrTruyXuat;
use App\Models\NhatKyCanhTac;
use App\Traits\ApiResponse;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class BatchController extends Controller
{
    use ApiResponse;

    /**
     * Lấy danh sách lô hàng thu hoạch cho màn kiểm kho và thống kê tồn kho tổng quát.
     *
     * Hỗ trợ tìm kiếm theo mã lô, tên lô canh tác, tên sản phẩm hoặc mã QR;
     * có thể lọc danh sách hiển thị theo trạng thái và mã lô canh tác.
     * Danh sách chịu các bộ lọc này, còn phần thống kê luôn tính trên toàn bộ lô hàng.
     */
    public function index(Request $request): JsonResponse
    {
        // Nạp trước các quan hệ dùng để hiển thị tên sản phẩm, mùa vụ, nhân viên,
        // QR, biến động kho và chứng nhận; tránh truy vấn lặp khi định dạng từng lô.
        $query = LoHang::with([
            'loCanhTac.sanPham:Ma_san_pham,Ten_san_pham,Don_vi_tinh,Hinh_anh_dai_dien',
            'loCanhTac.muaVu:Ma_mua_vu,Ten_mua_vu',
            'nhanVienPhuTrach:Ma_nguoi_dung,Ho_ten',
            'maQrTruyXuat',
            'bienDongKhos',
            'chungNhans',
        ])->latest('created_at');

        // Tìm kiếm theo từ khóa: mã lô, tên lô, tên nông sản, mã QR
        if ($request->filled('search')) {
            // Cắt khoảng trắng đầu/cuối; nhóm các điều kiện OR để chỉ cần khớp một loại thông tin.
            $keyword = trim($request->query('search'));
            $query->where(function ($q) use ($keyword) {
                $q->where('Ma_lo_hang', $keyword)
                    ->orWhereHas('loCanhTac', function ($plotQ) use ($keyword) {
                        $plotQ->where('Ten_lo', 'like', "%{$keyword}%")
                            ->orWhereHas('sanPham', function ($prodQ) use ($keyword) {
                                $prodQ->where('Ten_san_pham', 'like', "%{$keyword}%");
                            });
                    })
                    ->orWhereHas('maQrTruyXuat', function ($qrQ) use ($keyword) {
                        $qrQ->where('Chuoi_ma_qr', 'like', "%{$keyword}%");
                    });
            });
        }

        // Lọc theo trạng thái lô hàng
        if ($request->filled('status') && $request->query('status') !== 'ALL') {
            // Giá trị ALL là lựa chọn giao diện mang nghĩa không giới hạn trạng thái.
            $query->where('Trang_thai', $request->query('status'));
        }

        // Lọc theo lô canh tác
        if ($request->filled('plot_id')) {
            $query->where('Ma_lo_canh_tac', $request->query('plot_id'));
        }

        // Mỗi lô được chuyển sang cấu trúc API của màn kiểm kho; danh sách này chịu các bộ lọc request.
        $batches = $query->get()->map(function ($batch) {
            return $this->formatBatchResource($batch);
        });

        // Truy vấn độc lập, không áp dụng search/status/plot_id, để các thẻ thống kê vẫn phản ánh toàn kho.
        $allFormatted = LoHang::with([
            'loCanhTac.sanPham:Ma_san_pham,Ten_san_pham,Don_vi_tinh,Hinh_anh_dai_dien',
            'loCanhTac.muaVu:Ma_mua_vu,Ten_mua_vu',
            'nhanVienPhuTrach:Ma_nguoi_dung,Ho_ten',
            'maQrTruyXuat',
            'bienDongKhos',
            'chungNhans',
        ])->get()->map(fn($b) => $this->formatBatchResource($b));

        // Các chỉ số bên dưới dùng trạng thái hiệu lực do formatBatchResource tính,
        // nên phản ánh hạn dùng và số lượng tồn thay vì chỉ dựa vào trạng thái lưu trong CSDL.
        $stats = [
            // Tổng số lô thu hoạch trên toàn hệ thống.
            'total_batches'          => $allFormatted->count(),
            // Chỉ đếm lô đang ở trạng thái Còn hàng; lô Sắp hết hạn được thống kê riêng.
            'active_batches'         => $allFormatted->where('status', 'Con_hang')->count(),
            // Số lô còn tồn và hạn sử dụng trong khoảng hôm nay đến 2 ngày tới.
            'expiring_soon_batches'  => $allFormatted->where('status', 'Sap_het_han')->count(),
            // Số lô đã hết số lượng hoặc đã được đánh dấu hết hàng.
            'depleted_batches'       => $allFormatted->where('status', 'Het_hang')->count(),
            // Tổng sản lượng lúc thu hoạch, không trừ các lần xuất/hao hụt sau đó.
            'total_initial_qty'      => (float) $allFormatted->sum('harvest_quantity'),
            // Tồn hiện có của lô còn bán được, gồm cả lô sắp hết hạn; không cộng lô quá hạn/hết/hủy.
            'total_available_qty'    => (float) $allFormatted
                ->whereIn('status', ['Con_hang', 'Sap_het_han'])
                ->sum('remaining_quantity'),
        ];

        // Frontend nhận hai phần riêng: batches để hiển thị/lọc bảng, stats để hiển thị thẻ tổng quan.
        return $this->successResponse(
            message: 'Lấy danh sách lô hàng thu hoạch thành công.',
            data: [
                'batches' => $batches,
                'stats'   => $stats,
            ]
        );
    }

    /**
     * Tạo lô hàng thu hoạch từ một lô canh tác (CV04.18).
     *
     * Trong một transaction, hàm tạo tồn kho ban đầu, đánh dấu lô canh tác đã thu hoạch,
     * bổ sung nhật ký thu hoạch nếu chưa có và tạo mã QR để truy xuất nguồn gốc.
     */
    public function store(StoreBatchRequest $request): JsonResponse
    {
        // FormRequest đã chuẩn hóa tên trường giao diện và kiểm tra lô, ngày thu hoạch/HSD, sản lượng, ghi chú.
        $validated = $request->validated();
        $plotId = $validated['Ma_lo_canh_tac'];
        // Nạp sản phẩm để lấy đơn vị tính khi tự tạo nội dung nhật ký thu hoạch.
        $plot = LoCanhTac::with(['sanPham', 'muaVu'])->findOrFail($plotId);

        // Chuẩn hóa ngày về YYYY-MM-DD trước khi ghi vào các cột kiểu DATE.
        $harvestDate = Carbon::parse($validated['Ngay_thu_hoach'])->toDateString();
        $expiryDate = Carbon::parse($validated['Han_su_dung'])->toDateString();
        // Ép sản lượng về số thực để lưu nhất quán vào cột số lượng dạng decimal.
        $harvestQty = (float) $validated['So_luong_thu_hoach'];
        // Nếu không có người dùng đăng nhập thì dùng ID mặc định theo quy ước hiện tại của ứng dụng.
        $staffId = Auth::id() ?? 1;

        // Hạn dùng từ hôm nay đến hết 2 ngày tới được coi là sắp hết hạn; các trường hợp khác bắt đầu là còn hàng.
        $daysUntilExpiry = Carbon::today()->diffInDays(Carbon::parse($expiryDate), false);
        $status = ($daysUntilExpiry <= 2 && $daysUntilExpiry >= 0) ? 'Sap_het_han' : 'Con_hang';

        // Những thao tác tạo lô, đổi trạng thái canh tác, ghi nhật ký và tạo QR
        // cùng thành công hoặc cùng rollback nếu một bước phát sinh lỗi.
        $batch = DB::transaction(function () use ($plot, $staffId, $harvestDate, $expiryDate, $harvestQty, $status, $validated) {
            // 1. Tạo bản ghi lô hàng thu hoạch
            $newBatch = LoHang::create([
                'Ma_lo_canh_tac'          => $plot->Ma_lo_canh_tac,
                'Ma_nhan_vien_phu_trach'  => $staffId,
                'Ngay_thu_hoach'          => $harvestDate,
                'Han_su_dung'             => $expiryDate,
                'So_luong_thu_hoach'      => $harvestQty,
                'So_luong_con_lai'        => $harvestQty,
                'Trang_thai'              => $status,
            ]);

            // 2. Chuyển trạng thái lô canh tác sang 'Da_thu_hoach'
            if ($plot->Trang_thai !== 'Da_thu_hoach') {
                $plot->update(['Trang_thai' => 'Da_thu_hoach']);
            }

            // 3. Chỉ tạo một nhật ký loại Thu_hoach cho lô canh tác; nếu đã có thì không tạo trùng.
            $existingHarvestLog = NhatKyCanhTac::where('Ma_lo_canh_tac', $plot->Ma_lo_canh_tac)
                ->where('Loai_hoat_dong', 'Thu_hoach')
                ->exists();

            if (! $existingHarvestLog) {
                // Ghi_chu từ request được dùng làm nội dung nhật ký; nếu trống thì tạo nội dung mặc định.
                $logNote = ! empty($validated['Ghi_chu'])
                    ? $validated['Ghi_chu']
                    : "Thu hoạch nông sản hoàn tất. Sản lượng đạt {$harvestQty} " . ($plot->sanPham?->Don_vi_tinh ?? 'kg') . ". Đã khởi tạo lô hàng thành phẩm #LH-" . $newBatch->Ma_lo_hang . " nhập kho bảo quản.";

                NhatKyCanhTac::create([
                    'Ma_lo_canh_tac'      => $plot->Ma_lo_canh_tac,
                    'Ma_nhan_vien'        => $staffId,
                    'Loai_hoat_dong'      => 'Thu_hoach',
                    'Thoi_gian_thuc_hien' => $harvestDate . ' ' . date('H:i:s'),
                    'Noi_dung'            => $logNote,
                ]);
            }

            // 4. Tạo mã QR duy nhất dựa trên ngày thu hoạch, mã lô canh tác và mã lô hàng mới.
            // Request hiện có trường auto_generate_qr nhưng luồng này vẫn luôn tạo QR.
            $qrCodeString = sprintf(
                'QR-LH%s-P%s-%03d',
                Carbon::parse($harvestDate)->format('Ymd'),
                $plot->Ma_lo_canh_tac,
                $newBatch->Ma_lo_hang
            );

            MaQrTruyXuat::create([
                'Ma_lo_hang'        => $newBatch->Ma_lo_hang,
                'Ma_nhan_vien_tao'  => $staffId,
                'Chuoi_ma_qr'       => $qrCodeString,
                'Duong_dan_anh_qr'  => "/uploads/qr/qr_lh_{$newBatch->Ma_lo_hang}.png",
                'So_luot_quet'      => 0,
            ]);

            return $newBatch;
        });

        // Xóa các cache có thể chứa mùa vụ, nhật ký hoặc tồn kho cũ sau khi transaction hoàn tất.
        Cache::forget('farm_seasons_all');
        Cache::forget("farm_logs_plot_{$plot->Ma_lo_canh_tac}");
        $this->clearPublicCatalogCache();

        // Nạp dữ liệu liên quan để định dạng phản hồi mà không phát sinh truy vấn lặp.
        $batch->load([
            'loCanhTac.sanPham',
            'loCanhTac.muaVu',
            'nhanVienPhuTrach',
            'maQrTruyXuat',
            'bienDongKhos',
        ]);

        return $this->successResponse(
            message: "Tạo lô hàng thu hoạch #LH-{$batch->Ma_lo_hang} thành công.",
            data: $this->formatBatchResource($batch),
            status: 201
        );
    }

    /**
     * Lấy chi tiết một lô hàng cùng dữ liệu truy xuất nguồn gốc.
     *
     * Phản hồi gồm thông tin lô, dòng thời gian nhật ký canh tác và tệp đính kèm,
     * lịch sử biến động kho, cùng các chứng nhận liên quan.
     */
    public function show(int $id): JsonResponse
    {
        // Tải trước các quan hệ cần cho màn hình chi tiết để tránh truy vấn riêng cho từng bản ghi.
        $batch = LoHang::with([
            'loCanhTac.sanPham',
            'loCanhTac.muaVu',
            'loCanhTac.nhatKyCanhTacs.tepNhatKys',
            'loCanhTac.nhatKyCanhTacs.nhanVien:Ma_nguoi_dung,Ho_ten',
            'nhanVienPhuTrach:Ma_nguoi_dung,Ho_ten',
            'maQrTruyXuat',
            'bienDongKhos.nhanVien:Ma_nguoi_dung,Ho_ten',
            'chungNhans',
        ])->findOrFail($id);

        $formatted = $this->formatBatchResource($batch);

        // Sắp xếp nhật ký theo thời gian tăng dần để tạo dòng thời gian từ hoạt động cũ đến mới.
        // Mỗi mốc gồm loại hoạt động, thời điểm, nội dung, nhân viên và các tệp minh chứng.
        $formatted['timeline'] = $batch->loCanhTac?->nhatKyCanhTacs
            ->sortBy('Thoi_gian_thuc_hien')
            ->values()
            ->map(function ($log) {
                return [
                    'id'            => $log->Ma_nhat_ky,
                    'activity_type' => $log->Loai_hoat_dong,
                    'action_time'   => $log->Thoi_gian_thuc_hien?->format('Y-m-d H:i:s'),
                    'content'       => $log->Noi_dung,
                    'staff_name'    => $log->nhanVien?->Ho_ten ?? 'Kỹ thuật viên',
                    'media'         => $log->tepNhatKys->map(fn($m) => [
                        'id'   => $m->Ma_tep,
                        'type' => $m->Loai_tep,
                        'url'  => $m->Duong_dan,
                        'note' => $m->Mo_ta,
                    ]),
                ];
            });

        // Đính kèm các lần hao hụt/xuất hủy/điều chỉnh và tên nhân viên ghi nhận.
        $formatted['disposals'] = $batch->bienDongKhos->map(function ($bd) {
            return [
                'id'            => $bd->Ma_bien_dong,
                'type'          => $bd->Loai_bien_dong,
                'quantity'      => (float) $bd->So_luong,
                'reason'        => $bd->Ly_do,
                'recorded_at'   => $bd->Ngay_ghi_nhan,
                'staff_name'    => $bd->nhanVien?->Ho_ten ?? 'Nhân viên kho',
            ];
        });

        // Dùng bộ định dạng chung của chứng nhận để chi tiết lô và danh sách chứng nhận đồng nhất.
        $certController = app(CertificateController::class);
        $formatted['certificates'] = $batch->chungNhans
            ->sortByDesc('Ma_chung_nhan')
            ->values()
            ->map(fn($cert) => $certController->formatCertificateResource($cert));

        return $this->successResponse(
            message: 'Lấy thông tin chi tiết lô hàng thu hoạch thành công.',
            data: $formatted
        );
    }

    /**
     * Cập nhật hạn sử dụng hoặc trạng thái của lô hàng.
     *
     * Các trường là tùy chọn để client chỉ cần gửi nội dung muốn đổi.
     * Trường notes hiện được kiểm tra hợp lệ nhưng không được lưu vào bảng lô hàng.
     */
    public function update(Request $request, int $id): JsonResponse
    {
        // Dừng với lỗi 404 chuẩn của Laravel nếu mã lô không tồn tại.
        $batch = LoHang::findOrFail($id);

        // Hạn sử dụng không được sớm hơn ngày thu hoạch; trạng thái chỉ nhận các giá trị đã định nghĩa.
        // notes được chấp nhận tối đa 500 ký tự nhưng hiện không có lệnh gán/lưu bên dưới.
        $validated = $request->validate([
            'expiry_date' => ['nullable', 'date', 'after_or_equal:' . $batch->Ngay_thu_hoach],
            'status'      => ['nullable', 'string', 'in:Con_hang,Sap_het_han,Het_hang,Da_huy'],
            'notes'       => ['nullable', 'string', 'max:500'],
        ], [
            'expiry_date.after_or_equal' => 'Hạn sử dụng phải sau hoặc bằng ngày thu hoạch.',
            'status.in'                  => 'Trạng thái lô hàng không hợp lệ.',
        ]);

        // Chỉ cập nhật hạn dùng khi client gửi giá trị không rỗng.
        if (! empty($validated['expiry_date'])) {
            $batch->Han_su_dung = $validated['expiry_date'];
        }

        // Cho phép điều chỉnh trạng thái thủ công nếu request có gửi trạng thái hợp lệ.
        if (! empty($validated['status'])) {
            $batch->Trang_thai = $validated['status'];
        }

        // Lưu thay đổi và xóa cache catalog vì trạng thái/hạn dùng ảnh hưởng khả năng hiển thị tồn kho.
        $batch->save();
        $this->clearPublicCatalogCache();

        // Nạp quan hệ để phản hồi chứa cùng cấu trúc thông tin như danh sách và chi tiết lô.
        $batch->load([
            'loCanhTac.sanPham',
            'loCanhTac.muaVu',
            'nhanVienPhuTrach',
            'maQrTruyXuat',
            'bienDongKhos',
        ]);

        return $this->successResponse(
            message: 'Cập nhật lô hàng thu hoạch thành công.',
            data: $this->formatBatchResource($batch)
        );
    }

    /**
     * Ghi nhận hao hụt, xuất hủy hoặc điều chỉnh số lượng của một lô hàng (CV04.21 / UC18).
     *
     * Bản ghi lịch sử biến động và số lượng tồn mới được ghi trong cùng transaction,
     * để tránh trường hợp đã lưu lịch sử nhưng chưa trừ tồn (hoặc ngược lại).
     */
    public function recordWastage(Request $request, int $id): JsonResponse
    {
        // Đọc lô để kiểm tra số lượng ban đầu và trả 404 nếu mã lô không tồn tại.
        $batch = LoHang::findOrFail($id);

        // quantity phải dương và không vượt tồn hiện tại; type và lý do là bắt buộc.
        $validated = $request->validate([
            'quantity' => ['required', 'numeric', 'min:0.01', 'max:' . $batch->So_luong_con_lai],
            'type'     => ['required', 'string', 'in:Hao_hut,Xuat_huy,Dieu_chinh'],
            'reason'   => ['required', 'string', 'max:255'],
        ], [
            'quantity.required' => 'Vui lòng nhập số lượng hao hụt / xuất hủy.',
            'quantity.min'      => 'Số lượng phải lớn hơn 0.',
            'quantity.max'      => "Số lượng xuất hủy ({$request->input('quantity')}) không được vượt quá tồn kho còn lại ({$batch->So_luong_con_lai}).",
            'type.in'           => 'Loại biến động kho không hợp lệ.',
            'reason.required'   => 'Vui lòng nhập lý do hao hụt hoặc xuất hủy.',
        ]);

        // Khóa dòng lô trong transaction để các yêu cầu đồng thời không cùng trừ một lượng tồn cũ.
        DB::transaction(function () use ($id, $validated) {
            $lockedBatch = LoHang::lockForUpdate()->findOrFail($id);
            // Gắn người thao tác vào lịch sử; dùng ID mặc định nếu request không có người dùng xác thực.
            $staffId = Auth::id() ?? 1;
            $qty = (float) $validated['quantity'];

            // Tồn kho có thể đã đổi sau bước validate ban đầu; kiểm tra lại trên dòng đã khóa.
            if ($qty > (float) $lockedBatch->So_luong_con_lai) {
                abort(422, 'Số lượng xuất hủy vượt quá tồn kho còn lại.');
            }

            // 1. Thêm bản ghi biến động kho
            // Bản ghi này lưu loại, lượng thay đổi, lý do, nhân viên và thời điểm thao tác.
            BienDongKho::create([
                'Ma_lo_hang'     => $lockedBatch->Ma_lo_hang,
                'Ma_nhan_vien'   => $staffId,
                'Loai_bien_dong' => $validated['type'],
                'So_luong'       => $qty,
                'Ly_do'          => $validated['reason'],
                'Ngay_ghi_nhan'  => now(),
            ]);

            // 2. Trừ lượng biến động khỏi tồn, làm tròn theo độ chính xác của cột và không cho âm.
            $newRemaining = max(0, round((float) $lockedBatch->So_luong_con_lai - $qty, 2));
            $lockedBatch->So_luong_con_lai = $newRemaining;

            // diffInDays có dấu: số âm nghĩa là HSD đã qua; số từ 0 đến 2 nghĩa là sắp hết hạn.
            $daysLeft = Carbon::today()->diffInDays(Carbon::parse($lockedBatch->Han_su_dung), false);
            if ($newRemaining == 0) {
                // Hết toàn bộ tồn do xuất hủy thì đánh dấu đã hủy; các loại biến động khác là hết hàng.
                $lockedBatch->Trang_thai = $validated['type'] === 'Xuat_huy' ? 'Da_huy' : 'Het_hang';
            } elseif ($daysLeft <= 2 && $daysLeft >= 0) {
                // Còn tồn nhưng HSD trong vòng 2 ngày thì chuyển sang trạng thái sắp hết hạn.
                $lockedBatch->Trang_thai = 'Sap_het_han';
            }

            // Cập nhật tồn và trạng thái bên trong cùng transaction với bản ghi biến động.
            $lockedBatch->save();
        });

        // Tồn kho công khai đã thay đổi nên cần xóa cache catalog sau khi transaction commit.
        $this->clearPublicCatalogCache();

        // Làm mới model cũ và tải lịch sử vừa ghi để trả trạng thái mới nhất cho client.
        $batch->refresh()->load([
            'loCanhTac.sanPham',
            'loCanhTac.muaVu',
            'nhanVienPhuTrach',
            'maQrTruyXuat',
            'bienDongKhos',
        ]);

        return $this->successResponse(
            message: 'Ghi nhận hao hụt và cập nhật tồn kho thành công.',
            data: $this->formatBatchResource($batch)
        );
    }

    /**
     * Lấy lô canh tác kèm thông tin để giao diện bắt đầu quy trình tạo lô thu hoạch.
     *
     * Kết quả có mốc nhật ký thu hoạch mới nhất và số lô hàng đã tạo để giao diện
     * biết lô nào đã có thông tin thu hoạch. Truy vấn hiện trả tất cả lô, không loại
     * lô theo trạng thái hoặc số lô hàng hiện có.
     */
    public function eligiblePlots(): JsonResponse
    {
        // Tải sản phẩm, mùa vụ, nhật ký Thu_hoach mới nhất và các lô hàng hiện có.
        $plots = LoCanhTac::with([
            'sanPham:Ma_san_pham,Ten_san_pham,Don_vi_tinh,Hinh_anh_dai_dien',
            'muaVu:Ma_mua_vu,Ten_mua_vu',
            'nhatKyCanhTacs' => function ($q) {
                $q->where('Loai_hoat_dong', 'Thu_hoach')->latest('Thoi_gian_thuc_hien');
            },
            'loHangs',
        ])
            // Đưa lô đang canh tác lên trước; trong mỗi nhóm ưu tiên ngày gieo gần nhất.
            ->orderByRaw("CASE WHEN Trang_thai = 'Dang_canh_tac' THEN 0 ELSE 1 END")
            ->latest('Ngay_gieo_trong')
            ->get()
            ->map(function ($plot) {
                // Nhật ký đã được lọc và sắp xếp giảm dần khi eager-load, nên phần tử đầu là mốc mới nhất.
                $harvestLog = $plot->nhatKyCanhTacs->first();
                $existingBatchesCount = $plot->loHangs->count();

                // Trả cả dữ liệu hiển thị và các cờ để frontend quyết định cách mở luồng thu hoạch.
                return [
                    'id'                   => $plot->Ma_lo_canh_tac,
                    'plot_name'            => $plot->Ten_lo,
                    'area_m2'              => (float) $plot->Dien_tich,
                    'planting_date'        => $plot->Ngay_gieo_trong,
                    'status'               => $plot->Trang_thai,
                    'product_id'           => $plot->Ma_san_pham,
                    'product_name'         => $plot->sanPham?->Ten_san_pham,
                    'product_unit'         => $plot->sanPham?->Don_vi_tinh ?? 'kg',
                    'product_image'        => $plot->sanPham?->Hinh_anh_dai_dien,
                    'season_id'            => $plot->Ma_mua_vu,
                    'season_name'          => $plot->muaVu?->Ten_mua_vu,
                    'has_harvest_log'      => ! is_null($harvestLog),
                    'harvest_date'         => $harvestLog ? Carbon::parse($harvestLog->Thoi_gian_thuc_hien)->format('Y-m-d') : null,
                    'harvest_log_content'  => $harvestLog?->Noi_dung,
                    'existing_batches'     => $existingBatchesCount,
                ];
            });

        return $this->successResponse(
            message: 'Lấy danh sách lô canh tác sẵn sàng thu hoạch thành công.',
            data: $plots
        );
    }

    /**
     * Chuẩn hóa một model lô hàng thành cấu trúc JSON dùng chung cho các API.
     *
     * Ngoài các trường trong CSDL, hàm tính số ngày đến hạn dùng, cờ hết hạn/sắp hết hạn,
     * trạng thái và nhãn hiển thị hiệu lực; không ghi các giá trị tính toán này ngược vào CSDL.
     */
    private function formatBatchResource(LoHang $batch): array
    {
        // Dùng mốc đầu ngày để so sánh hạn dùng theo ngày, không bị lệch bởi giờ hiện tại.
        $today = Carbon::today();
        $expiry = Carbon::parse($batch->Han_su_dung)->startOfDay();
        // Giá trị âm cho biết HSD đã qua; giá trị 0 là hết hạn hôm nay.
        $daysUntilExpiry = (int) $today->diffInDays($expiry, false);
        $remainingQty = (float) $batch->So_luong_con_lai;

        // Chỉ coi là quá hạn khi vẫn còn hàng và trạng thái chưa bị kết thúc/hủy rõ ràng.
        $isExpired = $remainingQty > 0
            && $daysUntilExpiry < 0
            && ! in_array($batch->Trang_thai, ['Het_hang', 'Da_huy'], true);

        // Sắp hết hạn bao gồm hôm nay và hai ngày kế tiếp, với lô vẫn còn tồn và đang bán được.
        $isExpiringSoon = $remainingQty > 0
            && $daysUntilExpiry >= 0
            && $daysUntilExpiry <= 2
            && in_array($batch->Trang_thai, ['Con_hang', 'Sap_het_han'], true);

        // Thứ tự ưu tiên: đã hủy, hết tồn/hết hàng, quá hạn, sắp hết hạn, rồi mới còn hàng.
        $effectiveStatus = match (true) {
            $batch->Trang_thai === 'Da_huy' => 'Da_huy',
            $remainingQty <= 0 || $batch->Trang_thai === 'Het_hang' => 'Het_hang',
            $isExpired => 'Qua_han',
            $isExpiringSoon => 'Sap_het_han',
            default => 'Con_hang',
        };

        // Chuyển mã trạng thái nội bộ thành nhãn tiếng Việt để giao diện hiển thị.
        $statusLabel = match ($effectiveStatus) {
            'Con_hang'    => 'Còn hàng',
            'Sap_het_han' => 'Sắp hết hạn',
            'Qua_han'     => 'Quá hạn',
            'Het_hang'    => 'Hết hàng',
            'Da_huy'      => 'Đã hủy',
            default       => $batch->Trang_thai,
        };

        // QR có thể chưa được tạo; khi đó trường qr là null và batch_code sẽ dùng mã dự phòng bên dưới.
        $qr = $batch->maQrTruyXuat ? [
            'id'          => $batch->maQrTruyXuat->Ma_qr,
            'code'        => $batch->maQrTruyXuat->Chuoi_ma_qr,
            'image_url'   => $batch->maQrTruyXuat->Duong_dan_anh_qr,
            'scan_count'  => (int) $batch->maQrTruyXuat->So_luot_quet,
        ] : null;

        // Giữ mã lô có thể hiển thị kể cả với dữ liệu cũ chưa có bản ghi QR.
        $batchCode = $qr['code'] ?? sprintf('LH-%s-%03d', Carbon::parse($batch->Ngay_thu_hoach)->format('Ymd'), $batch->Ma_lo_hang);

        // Ánh xạ các quan hệ sang trường phẳng để frontend không cần biết cấu trúc model Eloquent.
        return [
            'id'                   => $batch->Ma_lo_hang,
            'batch_code'           => $batchCode,
            'plot_id'              => $batch->Ma_lo_canh_tac,
            'plot_name'            => $batch->loCanhTac?->Ten_lo ?? "Lô #{$batch->Ma_lo_canh_tac}",
            'season_name'          => $batch->loCanhTac?->muaVu?->Ten_mua_vu ?? 'Mùa vụ chung',
            'product_id'           => $batch->loCanhTac?->Ma_san_pham,
            'product_name'         => $batch->loCanhTac?->sanPham?->Ten_san_pham ?? 'Nông sản hữu cơ',
            'product_unit'         => $batch->loCanhTac?->sanPham?->Don_vi_tinh ?? 'kg',
            'product_image'        => $batch->loCanhTac?->sanPham?->Hinh_anh_dai_dien,
            'staff_id'             => $batch->Ma_nhan_vien_phu_trach,
            'staff_name'           => $batch->nhanVienPhuTrach?->Ho_ten ?? 'Kỹ thuật viên nông trại',
            'harvest_date'         => Carbon::parse($batch->Ngay_thu_hoach)->format('Y-m-d'),
            'expiry_date'          => Carbon::parse($batch->Han_su_dung)->format('Y-m-d'),
            'days_until_expiry'    => $daysUntilExpiry,
            'is_expiring_soon'     => $isExpiringSoon,
            'is_expired'           => $isExpired,
            'harvest_quantity'     => (float) $batch->So_luong_thu_hoach,
            'remaining_quantity'   => $remainingQty,
            'status'               => $effectiveStatus,
            'status_label'         => $statusLabel,
            'qr'                   => $qr,
            // Dùng collection đã eager-load nếu có; nếu chưa, lấy số lượng trực tiếp từ quan hệ.
            'certificates_count'   => $batch->relationLoaded('chungNhans') ? $batch->chungNhans->count() : $batch->chungNhans()->count(),
            // Tổng hiện cộng mọi loại biến động kho trong quan hệ, không chỉ Hao_hut/Xuat_huy.
            'wastage_total'        => (float) $batch->bienDongKhos->sum('So_luong'),
            'created_at'           => $batch->created_at?->toISOString(),
        ];
    }

    /**
     * Lấy danh sách lịch sử hao hụt, xuất hủy và điều chỉnh tồn kho trên toàn bộ lô hàng.
     *
     * Mỗi dòng lịch sử kèm mã lô, sản phẩm, đơn vị, lô canh tác, loại biến động,
     * số lượng, lý do, thời gian và nhân viên ghi nhận. Hiện truy vấn toàn bộ lịch sử,
     * không áp dụng phân trang hoặc bộ lọc request, và sắp xếp bản ghi mới nhất trước.
     */
    public function disposalsList(Request $request): JsonResponse
    {
        // Nạp quan hệ lô -> lô canh tác -> sản phẩm, QR và nhân viên để xây dựng các cột hiển thị
        // mà không phát sinh thêm truy vấn cho từng dòng (tránh N+1 query).
        $disposals = BienDongKho::with([
            'loHang.loCanhTac.sanPham',
            'loHang.maQrTruyXuat',
            'nhanVien:Ma_nguoi_dung,Ho_ten',
        ])
            // Hiển thị bản ghi mới nhất trước.
            ->latest('Ngay_ghi_nhan')
            ->get()
            ->map(function ($bd) {
                // Nếu chưa có QR thì tạo mã lô dự phòng; thông tin sản phẩm/lô/nhân viên
                // cũng có giá trị mặc định để bảng vẫn hiển thị được khi thiếu quan hệ.
                return [
                    'id'            => $bd->Ma_bien_dong,
                    'batch_id'      => $bd->Ma_lo_hang,
                    'batch_code'    => $bd->loHang?->maQrTruyXuat?->Chuoi_ma_qr ?? "LH-{$bd->Ma_lo_hang}",
                    'product_name'  => $bd->loHang?->loCanhTac?->sanPham?->Ten_san_pham ?? 'Nông sản',
                    'product_unit'  => $bd->loHang?->loCanhTac?->sanPham?->Don_vi_tinh ?? 'kg',
                    'plot_name'     => $bd->loHang?->loCanhTac?->Ten_lo ?? 'Lô canh tác',
                    // type là mã enum để frontend xử lý; type_label là nội dung tiếng Việt cho người dùng.
                    'type'          => $bd->Loai_bien_dong,
                    'type_label'    => match ($bd->Loai_bien_dong) {
                        'Hao_hut'   => 'Hao hụt tự nhiên',
                        'Xuat_huy'  => 'Xuất hủy hư hỏng',
                        'Dieu_chinh' => 'Điều chỉnh kiểm kê',
                        default     => $bd->Loai_bien_dong,
                    },
                    // quantity là lượng thay đổi được ghi trong phiếu; reason giải thích nguyên nhân phát sinh.
                    'quantity'      => (float) $bd->So_luong,
                    'reason'        => $bd->Ly_do,
                    // Chuẩn hóa thời điểm ghi nhận về định dạng ngày giờ mà giao diện đang dùng.
                    'recorded_at'   => Carbon::parse($bd->Ngay_ghi_nhan)->format('Y-m-d H:i:s'),
                    'staff_name'    => $bd->nhanVien?->Ho_ten ?? 'Kỹ thuật viên nông trại',
                ];
            });

        // Trả toàn bộ danh sách đã chuẩn hóa; giao diện dùng các trường trên để dựng bảng lịch sử.
        return $this->successResponse(
            message: 'Lấy lịch sử biến động kho thành công.',
            data: $disposals
        );
    }

    /**
     * Xóa cache danh mục công khai có thể bị ảnh hưởng khi tồn kho thay đổi.
     */
    private function clearPublicCatalogCache(): void
    {
        Cache::forget('public_catalog_products_v1');
        Cache::forget('public_categories_list');
    }
}
