<?php

namespace App\Http\Controllers\Api\Customer;

use App\Http\Controllers\Controller;
use App\Traits\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class CheckoutController extends Controller
{
    use ApiResponse;

    public function options(): JsonResponse
    {
        return $this->successResponse(
            message: 'Thanh toán trực tuyến hiện đang tạm khóa.',
            data: [
                'enabled' => false,
                'ready' => false,
                'message' => 'Vui lòng chọn thanh toán khi nhận hàng (COD).',
            ]
        );
    }

    public function store(Request $request): JsonResponse
    {
        throw ValidationException::withMessages([
            'order_id' => ['Thanh toán trực tuyến hiện đang tạm khóa. Vui lòng đặt hàng bằng COD.'],
        ]);
    }
}
