<?php

namespace App\Http\Controllers\Api\Callback\PayoutCallback;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use App\Models\User;
use App\Models\Report;

class PayoutCallbackController extends Controller
{
    /*
    |--------------------------------------------------------------------------
    | Custom Log Function (Safe for Arrays)
    |--------------------------------------------------------------------------
    */
    private function payoutLog($message, $data = null)
    {
        $logPath = storage_path('logs/callback/payout');

        if (!file_exists($logPath)) {
            mkdir($logPath, 0777, true);
        }

        $file = $logPath . '/callback_' . date('Y-m-d') . '.log';

        $text = "[" . date('Y-m-d H:i:s') . "] " . $message;

        if (!is_null($data)) {
            $text .= " " . json_encode($data, JSON_PRETTY_PRINT);
        }

        $text .= "\n";

        file_put_contents($file, $text, FILE_APPEND);
    }

    /*
    |--------------------------------------------------------------------------
    | Merchant Callback
    |--------------------------------------------------------------------------
    */
    public function merchantCallBackResponse(
        $callbackurl,
        $status,
        $txnid,
        $mytxnid,
        $amount,
        $referenceId,
        $timestamp
    ) {

        $postData = [
            'status'       => $status,
            'txnid'        => $txnid,
            'clienttxnid'  => $mytxnid,
            'amount'       => $amount,
            'UTR'          => $referenceId,
            'timestamp'    => $timestamp,
        ];

        $this->payoutLog("Sending Merchant Callback", [
            'url' => $callbackurl,
            'payload' => $postData
        ]);

        $ch = curl_init($callbackurl);

        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($postData));
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 15);
        curl_setopt($ch, CURLOPT_HTTPHEADER, [
            'Content-Type: application/json',
            'Accept: application/json'
        ]);

        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);

        if (curl_errno($ch)) {
            $this->payoutLog("Merchant Callback CURL Error", [
                'error' => curl_error($ch)
            ]);
        } else {
            $this->payoutLog("Merchant Callback Response", [
                'http_code' => $httpCode,
                'response'  => $response
            ]);
        }

        curl_close($ch);
    }

    /*
    |--------------------------------------------------------------------------
    | e2pay Callback
    |--------------------------------------------------------------------------
    */
    public function e2payCallback(Request $request)
    {
        // dd('heello');
        try {

            $this->payoutLog("========== NEW e2pay CALLBACK ==========");

            // Raw Body Log
            $rawBody = $request->getContent();
            $this->payoutLog("Raw Body", ['body' => $rawBody]);

            // Decode JSON
            $data = json_decode($rawBody, true);

            if (!$data) {
                $this->payoutLog("Invalid JSON Received");
                return response()->json(['status' => false], 400);
            }

            $this->payoutLog("Parsed Payload", $data);

            // ✅ According to your actual response
            $statusCode = $data['statusCode'] ?? null;
            $message    = $data['message'] ?? null;
            $orderId    = $data['orderId'] ?? null;
            $utr        = $data['Utr'] ?? null;

            if (!$orderId) {
                $this->payoutLog("Missing orderId");
                return response()->json(['status' => false], 400);
            }

            // Find pending report
            $report = Report::where('mytxnid', $orderId)
                ->where('product', 'payout')
                ->where('status', 'pending')
                ->first();

            if (!$report) {
                $this->payoutLog("No Pending Report Found", ['orderId' => $orderId]);
                return response()->json(['status' => true]);
            }

            $user = User::find($report->user_id);

            if (!$user) {
                $this->payoutLog("User Not Found", ['report_id' => $report->id]);
                return response()->json(['status' => false], 404);
            }

            /*
            |--------------------------------------------------------------------------
            | SUCCESS CASE (statusCode = 200)
            |--------------------------------------------------------------------------
            */
            if ($statusCode == 200 && strtolower($message) == 'success') {

                $report->update([
                    'status'      => 'success',
                    'payout_mode' => 'IMPS', // or UPI if fixed
                    'refno'       => $utr,
                    'payid'       => $utr,
                    'option4'     => 'E2PAY Success',
                ]);

                $this->payoutLog("Report Marked SUCCESS", [
                    'report_id' => $report->id
                ]);
            }
            /*
            |--------------------------------------------------------------------------
            | FAILED CASE
            |--------------------------------------------------------------------------
            */
            else {

                $totalRefund = $report->amount + $report->charge;

                // Refund wallet
                $user->increment('mainwallet', $totalRefund);

                $report->update([
                    'status'      => 'refunded',
                    'remark'      => "Refunded ₹{$totalRefund} to wallet",
                    'payout_mode' => 'IMPS',
                    'option4'     => 'E2PAY failed',
                ]);

                $this->payoutLog("Refund Processed", [
                    'user_id' => $user->id,
                    'amount'  => $totalRefund
                ]);
            }

            /*
            |--------------------------------------------------------------------------
            | Merchant Callback
            |--------------------------------------------------------------------------
            */
            if (!empty($user->payout_callback)) {

                $merchantStatus = ($statusCode == 200) ? 'SUCCESS' : 'FAILED';

                $this->merchantCallBackResponse(
                    $user->payout_callback,
                    $merchantStatus,
                    $report->txnid,
                    $orderId,
                    $report->amount,
                    $utr,
                    now()
                );
            }

            return response()->json(['status' => true]);

        } catch (\Exception $e) {

            $this->payoutLog("e2pay Callback Exception", [
                'message' => $e->getMessage(),
                'trace'   => $e->getTraceAsString()
            ]);

            return response()->json(['status' => false], 500);
        }
    }

    public function e2payVanCallback(Request $request)
    {
        // dd("Hello Yuvraj Mishra");
        try {

            $this->payoutLog("========== NEW e2pay VAN CALLBACK ==========");

            // Raw Body Log
            $rawBody = $request->getContent();
            $this->payoutLog("Raw Body", ['body' => $rawBody]);

            // Decode JSON
            $data = json_decode($rawBody, true);

            if (!$data) {
                $this->payoutLog("Invalid JSON Received");
                return response()->json(['status' => false], 400);
            }

            $this->payoutLog("Parsed Payload", $data);

            // ✅ According to your actual response
            $statusCode = $data['statusCode'] ?? null;
            $message    = $data['message'] ?? null;
            $orderId    = $data['orderId'] ?? null;
            $utr        = $data['Utr'] ?? null;

            if (!$orderId) {
                $this->payoutLog("Missing orderId");
                return response()->json(['status' => false], 400);
            }

            // Find pending report
            $report = Report::where('mytxnid', $orderId)
                ->where('product', 'payout')
                ->where('status', 'pending')
                ->first();

            if (!$report) {
                $this->payoutLog("No Pending Report Found", ['orderId' => $orderId]);
                return response()->json(['status' => true]);
            }

            $user = User::find($report->user_id);

            if (!$user) {
                $this->payoutLog("User Not Found", ['report_id' => $report->id]);
                return response()->json(['status' => false], 404);
            }

            /*
            |--------------------------------------------------------------------------
            | SUCCESS CASE (statusCode = 200)
            |--------------------------------------------------------------------------
            */
            if ($statusCode == 200 && strtolower($message) == 'success') {

                $report->update([
                    'status'      => 'success',
                    'payout_mode' => 'IMPS', // or UPI if fixed
                    'refno'       => $utr,
                    'payid'       => $utr,
                    'option4'     => 'E2PAY Success',
                ]);

                $this->payoutLog("Report Marked SUCCESS", [
                    'report_id' => $report->id
                ]);
            }
            /*
            |--------------------------------------------------------------------------
            | FAILED CASE
            |--------------------------------------------------------------------------
            */
            else {

                $totalRefund = $report->amount + $report->charge;

                // Refund wallet
                $user->increment('mainwallet', $totalRefund);

                $report->update([
                    'status'      => 'refunded',
                    'remark'      => "Refunded ₹{$totalRefund} to wallet",
                    'payout_mode' => 'IMPS',
                    'option4'     => 'E2PAY failed',
                ]);

                $this->payoutLog("Refund Processed", [
                    'user_id' => $user->id,
                    'amount'  => $totalRefund
                ]);
            }

            /*
            |--------------------------------------------------------------------------
            | Merchant Callback
            |--------------------------------------------------------------------------
            */
            if (!empty($user->payout_callback)) {

                $merchantStatus = ($statusCode == 200) ? 'SUCCESS' : 'FAILED';

                $this->merchantCallBackResponse(
                    $user->payout_callback,
                    $merchantStatus,
                    $report->txnid,
                    $orderId,
                    $report->amount,
                    $utr,
                    now()
                );
            }

            return response()->json(['status' => true]);

        } catch (\Exception $e) {

            $this->payoutLog("e2pay Callback Exception", [
                'message' => $e->getMessage(),
                'trace'   => $e->getTraceAsString()
            ]);

            return response()->json(['status' => false], 500);
        }
    }

        public function IdfcCallback(Request $request)
    {
        try {
        //    dd("helo");
            $this->payoutLog("========== NEW IDFC CALLBACK ==========");

            // Raw Body Log
            $rawBody = $request->getContent();
            $this->payoutLog("Raw Body", ['body' => $rawBody]);

            // Decode JSON
            $data = json_decode($rawBody, true);

            if (!$data) {
                $this->payoutLog("Invalid JSON Received");
                return response()->json(['status' => false], 400);
            }

            $this->payoutLog("Parsed Payload", $data);

            // ✅ According to your actual response
            $statusCode = $data['statusCode'] ?? null;
            $message    = $data['message'] ?? null;
            $orderId    = $data['orderId'] ?? null;
            $utr        = $data['Utr'] ?? null;

            if (!$orderId) {
                $this->payoutLog("Missing orderId");
                return response()->json(['status' => false], 400);
            }

            // Find pending report
            $report = Report::where('mytxnid', $orderId)
                ->where('product', 'payout')
                ->where('status', 'pending')
                ->first();

            if (!$report) {
                $this->payoutLog("No Pending Report Found", ['orderId' => $orderId]);
                return response()->json(['status' => true]);
            }

            $user = User::find($report->user_id);

            if (!$user) {
                $this->payoutLog("User Not Found", ['report_id' => $report->id]);
                return response()->json(['status' => false], 404);
            }

            /*
            |--------------------------------------------------------------------------
            | SUCCESS CASE (statusCode = 200)
            |--------------------------------------------------------------------------
            */
            if ($statusCode == 200 && strtolower($message) == 'success') {

                $report->update([
                    'status'      => 'success',
                    'payout_mode' => 'IMPS', // or UPI if fixed
                    'refno'       => $utr,
                    'payid'       => $utr,
                    'option4'     => 'E2PAY Success',
                ]);

                $this->payoutLog("Report Marked SUCCESS", [
                    'report_id' => $report->id
                ]);
            }
            /*
            |--------------------------------------------------------------------------
            | FAILED CASE
            |--------------------------------------------------------------------------
            */
            else {

                $totalRefund = $report->amount + $report->charge;

                // Refund wallet
                $user->increment('mainwallet', $totalRefund);

                $report->update([
                    'status'      => 'refunded',
                    'remark'      => "Refunded ₹{$totalRefund} to wallet",
                    'payout_mode' => 'IMPS',
                    'option4'     => 'E2PAY failed',
                ]);

                $this->payoutLog("Refund Processed", [
                    'user_id' => $user->id,
                    'amount'  => $totalRefund
                ]);
            }

            /*
            |--------------------------------------------------------------------------
            | Merchant Callback
            |--------------------------------------------------------------------------
            */
            if (!empty($user->payout_callback)) {

                $merchantStatus = ($statusCode == 200) ? 'SUCCESS' : 'FAILED';

                $this->merchantCallBackResponse(
                    $user->payout_callback,
                    $merchantStatus,
                    $report->txnid,
                    $orderId,
                    $report->amount,
                    $utr,
                    now()
                );
            }

            return response()->json(['status' => true]);

        } catch (\Exception $e) {

            $this->payoutLog("e2pay Callback Exception", [
                'message' => $e->getMessage(),
                'trace'   => $e->getTraceAsString()
            ]);

            return response()->json(['status' => false], 500);
        }
    }
}