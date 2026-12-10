<?php

namespace App\PaperTrading;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TradingController
{
    public function __construct(private readonly Trading $trading) {}

    public function submit(Request $request): JsonResponse
    {
        [$status, $response] = $this->trading->submit($request->user()->id, $request->input());

        return response()->json($response, $status);
    }

    public function cancel(Request $request, string $orderId): JsonResponse
    {
        $id = filter_var($orderId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        if ($id === false) {
            return response()->json(['message' => '查無此委託。'], 404);
        }

        [$status, $response] = $this->trading->cancel($request->user()->id, $id, $request->input());

        return response()->json($response, $status);
    }

    public function command(Request $request, string $commandId): JsonResponse
    {
        $result = $this->trading->lookup($request->user()->id, $commandId);

        return $result === null
            ? response()->json(['message' => '目前查無此指令。'], 404)
            : response()->json($result);
    }

    public function amend(Request $request, string $orderId): JsonResponse
    {
        $id = filter_var($orderId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        if ($id === false) {
            return response()->json(['message' => '查無此委託。'], 404);
        }

        [$status, $response] = $this->trading->amend($request->user()->id, $id, $request->input());

        return response()->json($response, $status);
    }

    public function account(Request $request): JsonResponse
    {
        return response()->json($this->trading->account($request->user()->id));
    }
}
