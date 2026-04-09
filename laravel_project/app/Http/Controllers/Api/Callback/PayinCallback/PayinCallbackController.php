<?php

namespace App\Http\Controllers\Api\Callback\PayinCallback;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\DB;
use App\Models\User;
use App\Models\Report;

class PayinCallbackController extends Controller
{
    /**
     * Send callback to merchant.
     */
     private function payinLog($message, $data = []){
         
         $log_path = storage_path('logs/callback/payin');
         
         if(!file_exists($log_path)){
             mkdir($log_path, 0777,true);
         }
         $file = $log_path . '/AIRPay_' . date('Y-m-d') . '.log';
         
         $text = ' [ '. date('Y-m-d H:i:s') . ' ] '. " : " . $message;
         
         if(!empty($data)){
             $text .= " " .json_encode($data);
         }
         $text .= "\n\n";
         file_put_contents($file, $text, FILE_APPEND);
         
         
     }
////////////////////////////////////////////////////////////////////////////////            
    public function merchantCallBackResponse($callbackurl, $status, $txnid, $mytxnid, $amount, $referenceId, $timestamp)
    {
        $this->payinLog("Callback function called", [
            'callbackurl' => $callbackurl,
            'status' => $status,
            'txnid' => $txnid,
            'clienttxnid' => $mytxnid,
            'amount' => $amount,
            'UTR' => $referenceId,
            'timestamp' => $timestamp,
        ]);

        $postData = [
            'status' => $status,
            'txnid' => $txnid,
            'clienttxnid' => $mytxnid,
            'amount' => $amount,
            'UTR' => $referenceId,
            'timestamp' => $timestamp,
        ];

        $ch = curl_init($callbackurl);

        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($postData),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_USERAGENT => 'OmishaWebhookBot/1.0',
            CURLOPT_TIMEOUT => 300,
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'Accept: application/json',
            ],
        ]);

        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);

        if (curl_errno($ch)) {
            $error = curl_error($ch);
            Log::error("Callback Error: $error", [
                'callbackurl' => $callbackurl,
                'data' => $postData
            ]);
        } else {
            $this->payinLog("Callback sent", [
                'url' => $callbackurl,
                'data' => $postData,
                'http_code' => $httpCode,
                'response' => $response
            ]);
        }

        curl_close($ch);
    }

    /**
     * Handle Airpay callback.
     */
////////////////////////////////////////////////////////////////////////////////
    public function airpaycallbkp(Request $request)
    {
        $this->payinLog("airpay log");
    
        $this->payinLog('Airpay Callback Received', [
            'request_array' => $request->all(),
            'raw_content' => $request->getContent()
        ]);
    
        DB::table('micro_logs')->insert([
            'product_response' => json_encode($request->all()),
            'product_name' => 'Airpay',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    
        $data = json_decode($request->getContent(), true);
    
        if (!$data) {
            $this->payinLog('Failed to decode Airpay response', ['input' => $request->getContent()]);
            return response()->json(['status' => false, 'message' => 'Invalid response']);
        }
    
        $payid = $data['decodedResponse']['data']['orderid'] ?? null;
        $airpayStatus = $data['decodedResponse']['data']['transaction_payment_status'] ?? null;
        $timestamp = $data['timestamp'] ?? null;
    
        if (!$payid) {
            $this->payinLog('payid missing in Airpay response', ['response' => $data]);
            return response()->json(['status' => false, 'message' => 'Order ID missing']);
        }
    
        $report = Report::where('mytxnid', $payid)
            ->where('status', 'initiated')
            ->where('product', 'UPI')
            ->first();
    
        if (!$report) {
            $this->payinLog('No report found for payid', ['payid' => $payid]);
            return response()->json(['status' => false, 'message' => 'Report not found']);
        }
    
        $user = User::find($report->user_id);
        $refno = $data['decodedResponse']['data']['rrn'] ?? null;
    
        $updateOrder = [
            'option2' => $data['decodedResponse']['data']['transaction_payment_status'] ?? $data['decodedResponse']['data']['reason'] ?? $data['decodedResponse']['data']['transaction_reason'] ?? null,
            'option3' => $data['decodedResponse']['data']['ap_securehash'] ?? null,
        ];
    
        if ($airpayStatus === 'FAIL') {
            $updateOrder['option2'] = $data['decodedResponse']['data']['transaction_payment_status'] ?? $data['decodedResponse']['data']['reason'] ?? $data['decodedResponse']['data']['transaction_reason'] ?? null;
        }
    
        if ($refno) {
            $updateOrder['refno'] = $refno;
        }
    
        $updateOrder['status'] = $airpayStatus === 'SUCCESS'
            ? 'success'
            : ($airpayStatus === 'FAIL' ? 'failed' : $report->status);
    
        // ✅ Update report first
        $report->update($updateOrder);
    
        $this->payinLog("Report updated", [
            'report_id' => $report->id,
            'update' => $updateOrder
        ]);
    
        /*
        |--------------------------------------------------------------------------
        | 🔥 WALLET UPDATE + DESCRIPTION UPDATE
        |--------------------------------------------------------------------------
        */
    
        if ($airpayStatus === 'SUCCESS') {
    
            $this->payinLog('Wallet credit started', [
                'user_id' => $user->id,
                'report_id' => $report->id,
                'amount' => $report->amount
            ]);
    
            // Update wallet
            $user->rolling_amount = ($user->rolling_amount ?? 0) + ($report->payin_rolling_amount ?? 0);
            $user->payin_wallet   = ($user->payin_wallet ?? 0) + ($report->payin_amount ?? 0);
            $user->total_charges  = ($user->total_charges ?? 0) + ($report->profit ?? 0);
            $user->save();
    
            // ✅ Update description = Payment counted
            $report->update([
                'description' => 'Payment counted'
            ]);
    
            $this->payinLog('Wallet credit completed', [
                'rolling_amount' => $user->rolling_amount,
                'payin_wallet' => $user->payin_wallet,
                'total_charges' => $user->total_charges,
            ]);
        }
    
        /*
        |--------------------------------------------------------------------------
        | END WALLET UPDATE
        |--------------------------------------------------------------------------
        */
    
        if ($user->payin_callback) {
            $this->payinLog('Calling merchant callback', [
                'callbackurl' => $user->payin_callback,
                'status' => $airpayStatus,
                'txnid' => $report->txnid,
                'mytxnid' => $report->mytxnid,
                'amount' => $report->amount,
                'refno' => $refno,
                'timestamp' => $timestamp
            ]);
    
            $this->merchantCallBackResponse(
                $user->payin_callback,
                $airpayStatus,
                $report->txnid,
                $report->mytxnid,
                $report->amount,
                $refno,
                $timestamp
            );
        }
    
        $this->payinLog('Airpay callback processing finished');
    
        return response()->json(['status' => true, 'message' => 'AIRPAY Ready to work']);
    }
////////////////////////////////////////////////////////////////////////////////    
    public function omishacallbkp(Request $request)
    {
        $this->payinLog("omisha log");
    
        $this->payinLog('omisha Callback Received', [
            'request_array' => $request->all(),
            'raw_content' => $request->getContent()
        ]);
    
        DB::table('micro_logs')->insert([
            'product_response' => json_encode($request->all()),
            'product_name' => 'Airpay',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    
        $data = json_decode($request->getContent(), true);
    
        if (!$data) {
            $this->payinLog('Failed to decode omisha response', ['input' => $request->getContent()]);
            return response()->json(['status' => false, 'message' => 'Invalid response']);
        }
    
        $payid = $data['decodedResponse']['data']['orderid'] ?? null;
        $airpayStatus = $data['decodedResponse']['data']['transaction_payment_status'] ?? null;
        $timestamp = $data['timestamp'] ?? null;
    
        if (!$payid) {
            $this->payinLog('payid missing in Airpay response', ['response' => $data]);
            return response()->json(['status' => false, 'message' => 'Order ID missing']);
        }
    
        $report = Report::where('mytxnid', $payid)
            ->where('status', 'initiated')
            ->where('product', 'UPI')
            ->first();
    
        if (!$report) {
            $this->payinLog('No report found for payid', ['payid' => $payid]);
            return response()->json(['status' => false, 'message' => 'Report not found']);
        }
    
        $user = User::find($report->user_id);
        $refno = $data['decodedResponse']['data']['rrn'] ?? null;
    
        // $updateOrder = [
        //     'option2' => $data['decodedResponse']['data']['charge_type'] ?? null,
        //     'option3' => $data['decodedResponse']['data']['ap_securehash'] ?? null,
        // ];
    
        // if ($airpayStatus === 'FAIL') {
        //     $updateOrder['option2'] = $data['decodedResponse']['data']['reason'] ?? null;
        // }
        
        $updateOrder = [
            'option2' => $data['decodedResponse']['data']['transaction_payment_status'] ?? $data['decodedResponse']['data']['reason'] ?? $data['decodedResponse']['data']['transaction_reason'] ?? null,
            'option3' => $data['decodedResponse']['data']['ap_securehash'] ?? null,
        ];
    
        if ($airpayStatus === 'FAIL') {
            $updateOrder['option2'] = $data['decodedResponse']['data']['transaction_payment_status'] ?? $data['decodedResponse']['data']['reason'] ?? $data['decodedResponse']['data']['transaction_reason'] ?? null;
        }
    
        if ($refno) {
            $updateOrder['refno'] = $refno;
        }
    
        $updateOrder['status'] = $airpayStatus === 'SUCCESS'
            ? 'success'
            : ($airpayStatus === 'FAIL' ? 'failed' : $report->status);
    
        // ✅ Update report first
        $report->update($updateOrder);
    
        $this->payinLog("Report updated", [
            'report_id' => $report->id,
            'update' => $updateOrder
        ]);
    
        /*
        |--------------------------------------------------------------------------
        | 🔥 WALLET UPDATE + DESCRIPTION UPDATE
        |--------------------------------------------------------------------------
        */
    
        if ($airpayStatus === 'SUCCESS') {
    
            $this->payinLog('Wallet credit started', [
                'user_id' => $user->id,
                'report_id' => $report->id,
                'amount' => $report->amount
            ]);
    
            // Update wallet
            $user->rolling_amount = ($user->rolling_amount ?? 0) + ($report->payin_rolling_amount ?? 0);
            $user->payin_wallet   = ($user->payin_wallet ?? 0) + ($report->payin_amount ?? 0);
            $user->total_charges  = ($user->total_charges ?? 0) + ($report->profit ?? 0);
            $user->save();
    
            // ✅ Update description = Payment counted
            $report->update([
                'description' => 'Payment counted'
            ]);
    
            $this->payinLog('Wallet credit completed', [
                'rolling_amount' => $user->rolling_amount,
                'payin_wallet' => $user->payin_wallet,
                'total_charges' => $user->total_charges,
            ]);
        }
    
        /*
        |--------------------------------------------------------------------------
        | END WALLET UPDATE
        |--------------------------------------------------------------------------
        */
    
        if ($user->payin_callback) {
            $this->payinLog('Calling merchant callback', [
                'callbackurl' => $user->payin_callback,
                'status' => $airpayStatus,
                'txnid' => $report->txnid,
                'mytxnid' => $report->mytxnid,
                'amount' => $report->amount,
                'refno' => $refno,
                'timestamp' => $timestamp
            ]);
    
            $this->merchantCallBackResponse(
                $user->payin_callback,
                $airpayStatus,
                $report->txnid,
                $report->mytxnid,
                $report->amount,
                $refno,
                $timestamp
            );
        }
    
        $this->payinLog('omisha callback processing finished');
    
        return response()->json(['status' => true, 'message' => 'omisha Ready to work']);
    }
////////////////////////////////////////////////////////////////////////////////
    public function ebookcallbkp(Request $request)
    {
        $this->payinLog("Ebook_spay log");
    
        $this->payinLog('Ebook_spay Callback Received', [
            'request_array' => $request->all(),
            'raw_content' => $request->getContent()
        ]);
    
        DB::table('micro_logs')->insert([
            'product_response' => json_encode($request->all()),
            'product_name' => 'Airpay',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    
        $data = json_decode($request->getContent(), true);
    
        if (!$data) {
            $this->payinLog('Failed to decode Ebook_spay response', ['input' => $request->getContent()]);
            return response()->json(['status' => false, 'message' => 'Invalid response']);
        }
    
        $payid = $data['decodedResponse']['data']['orderid'] ?? null;
        $airpayStatus = $data['decodedResponse']['data']['transaction_payment_status'] ?? null;
        $timestamp = $data['timestamp'] ?? null;
    
        if (!$payid) {
            $this->payinLog('payid missing in Ebook_spay response', ['response' => $data]);
            return response()->json(['status' => false, 'message' => 'Order ID missing']);
        }
    
        $report = Report::where('mytxnid', $payid)
            ->where('status', 'initiated')
            ->where('product', 'UPI')
            ->first();
    
        if (!$report) {
            $this->payinLog('No report found for payid', ['payid' => $payid]);
            return response()->json(['status' => false, 'message' => 'Report not found']);
        }
    
        $user = User::find($report->user_id);
        $refno = $data['decodedResponse']['data']['rrn'] ?? null;
    
        // $updateOrder = [
        //     'option2' => $data['decodedResponse']['data']['charge_type'] ?? null,
        //     'option3' => $data['decodedResponse']['data']['ap_securehash'] ?? null,
        // ];
    
        // if ($airpayStatus === 'FAIL') {
        //     $updateOrder['option2'] = $data['decodedResponse']['data']['reason'] ?? null;
        // }
        
        $updateOrder = [
            'option2' => $data['decodedResponse']['data']['transaction_payment_status'] ?? $data['decodedResponse']['data']['reason'] ?? $data['decodedResponse']['data']['transaction_reason'] ?? null,
            'option3' => $data['decodedResponse']['data']['ap_securehash'] ?? null,
        ];
    
        if ($airpayStatus === 'FAIL') {
            $updateOrder['option2'] = $data['decodedResponse']['data']['transaction_payment_status'] ?? $data['decodedResponse']['data']['reason'] ?? $data['decodedResponse']['data']['transaction_reason'] ?? null;
        }
    
        if ($refno) {
            $updateOrder['refno'] = $refno;
        }
    
        $updateOrder['status'] = $airpayStatus === 'SUCCESS'
            ? 'success'
            : ($airpayStatus === 'FAIL' ? 'failed' : $report->status);
    
        // ✅ Update report first
        $report->update($updateOrder);
    
        $this->payinLog("Report updated", [
            'report_id' => $report->id,
            'update' => $updateOrder
        ]);
    
        /*
        |--------------------------------------------------------------------------
        | 🔥 WALLET UPDATE + DESCRIPTION UPDATE
        |--------------------------------------------------------------------------
        */
    
        if ($airpayStatus === 'SUCCESS') {
    
            $this->payinLog('Wallet credit started', [
                'user_id' => $user->id,
                'report_id' => $report->id,
                'amount' => $report->amount
            ]);
    
            // Update wallet
            $user->rolling_amount = ($user->rolling_amount ?? 0) + ($report->payin_rolling_amount ?? 0);
            $user->payin_wallet   = ($user->payin_wallet ?? 0) + ($report->payin_amount ?? 0);
            $user->total_charges  = ($user->total_charges ?? 0) + ($report->profit ?? 0);
            $user->save();
    
            // ✅ Update description = Payment counted
            $report->update([
                'description' => 'Payment counted'
            ]);
    
            $this->payinLog('Wallet credit completed', [
                'rolling_amount' => $user->rolling_amount,
                'payin_wallet' => $user->payin_wallet,
                'total_charges' => $user->total_charges,
            ]);
        }
    
        /*
        |--------------------------------------------------------------------------
        | END WALLET UPDATE
        |--------------------------------------------------------------------------
        */
    
        if ($user->payin_callback) {
            $this->payinLog('Calling merchant callback', [
                'callbackurl' => $user->payin_callback,
                'status' => $airpayStatus,
                'txnid' => $report->txnid,
                'mytxnid' => $report->mytxnid,
                'amount' => $report->amount,
                'refno' => $refno,
                'timestamp' => $timestamp
            ]);
    
            $this->merchantCallBackResponse(
                $user->payin_callback,
                $airpayStatus,
                $report->txnid,
                $report->mytxnid,
                $report->amount,
                $refno,
                $timestamp
            );
        }
    
        $this->payinLog('Ebook_spay callback processing finished');
    
        return response()->json(['status' => true, 'message' => 'Ebook_spay Ready to work']);
    }
////////////////////////////////////////////////////////////////////////////////   
    public function soulfulcallbkp(Request $request)
    {
        $this->payinLog("airpay log");
    
        $this->payinLog('Airpay Callback Received', [
            'request_array' => $request->all(),
            'raw_content' => $request->getContent()
        ]);
    
        DB::table('micro_logs')->insert([
            'product_response' => json_encode($request->all()),
            'product_name' => 'Airpay',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    
        $data = json_decode($request->getContent(), true);
    
        if (!$data) {
            $this->payinLog('Failed to decode Airpay response', ['input' => $request->getContent()]);
            return response()->json(['status' => false, 'message' => 'Invalid response']);
        }
    
        $payid = $data['decodedResponse']['data']['orderid'] ?? null;
        $airpayStatus = $data['decodedResponse']['data']['transaction_payment_status'] ?? null;
        $timestamp = $data['timestamp'] ?? null;
    
        if (!$payid) {
            $this->payinLog('payid missing in Airpay response', ['response' => $data]);
            return response()->json(['status' => false, 'message' => 'Order ID missing']);
        }
    
        $report = Report::where('mytxnid', $payid)
            ->where('status', 'initiated')
            ->where('product', 'UPI')
            ->first();
    
        if (!$report) {
            $this->payinLog('No report found for payid', ['payid' => $payid]);
            return response()->json(['status' => false, 'message' => 'Report not found']);
        }
    
        $user = User::find($report->user_id);
        $refno = $data['decodedResponse']['data']['rrn'] ?? null;
    
        // $updateOrder = [
        //     'option2' => $data['decodedResponse']['data']['charge_type'] ?? null,
        //     'option3' => $data['decodedResponse']['data']['ap_securehash'] ?? null,
        // ];
    
        // if ($airpayStatus === 'FAIL') {
        //     $updateOrder['option2'] = $data['decodedResponse']['data']['reason'] ?? null;
        // }
        
        $updateOrder = [
            'option2' => $data['decodedResponse']['data']['transaction_payment_status'] ?? $data['decodedResponse']['data']['reason'] ?? $data['decodedResponse']['data']['transaction_reason'] ?? null,
            'option3' => $data['decodedResponse']['data']['ap_securehash'] ?? null,
        ];
    
        if ($airpayStatus === 'FAIL') {
            $updateOrder['option2'] = $data['decodedResponse']['data']['transaction_payment_status'] ?? $data['decodedResponse']['data']['reason'] ?? $data['decodedResponse']['data']['transaction_reason'] ?? null;
        }
    
        if ($refno) {
            $updateOrder['refno'] = $refno;
        }
    
        $updateOrder['status'] = $airpayStatus === 'SUCCESS'
            ? 'success'
            : ($airpayStatus === 'FAIL' ? 'failed' : $report->status);
    
        // ✅ Update report first
        $report->update($updateOrder);
    
        $this->payinLog("Report updated", [
            'report_id' => $report->id,
            'update' => $updateOrder
        ]);
    
        /*
        |--------------------------------------------------------------------------
        | 🔥 WALLET UPDATE + DESCRIPTION UPDATE
        |--------------------------------------------------------------------------
        */
    
        if ($airpayStatus === 'SUCCESS') {
    
            $this->payinLog('Wallet credit started', [
                'user_id' => $user->id,
                'report_id' => $report->id,
                'amount' => $report->amount
            ]);
    
            // Update wallet
            $user->rolling_amount = ($user->rolling_amount ?? 0) + ($report->payin_rolling_amount ?? 0);
            $user->payin_wallet   = ($user->payin_wallet ?? 0) + ($report->payin_amount ?? 0);
            $user->total_charges  = ($user->total_charges ?? 0) + ($report->profit ?? 0);
            $user->save();
    
            // ✅ Update description = Payment counted
            $report->update([
                'description' => 'Payment counted'
            ]);
    
            $this->payinLog('Wallet credit completed', [
                'rolling_amount' => $user->rolling_amount,
                'payin_wallet' => $user->payin_wallet,
                'total_charges' => $user->total_charges,
            ]);
        }
    
        /*
        |--------------------------------------------------------------------------
        | END WALLET UPDATE
        |--------------------------------------------------------------------------
        */
    
        if ($user->payin_callback) {
            $this->payinLog('Calling merchant callback', [
                'callbackurl' => $user->payin_callback,
                'status' => $airpayStatus,
                'txnid' => $report->txnid,
                'mytxnid' => $report->mytxnid,
                'amount' => $report->amount,
                'refno' => $refno,
                'timestamp' => $timestamp
            ]);
    
            $this->merchantCallBackResponse(
                $user->payin_callback,
                $airpayStatus,
                $report->txnid,
                $report->mytxnid,
                $report->amount,
                $refno,
                $timestamp
            );
        }
    
        $this->payinLog('Airpay callback processing finished');
    
        return response()->json(['status' => true, 'message' => 'AIRPAY Ready to work']);
    }

////////////////////////////////////////////////////////////////////////////////
    public function nxtcallbkp(Request $request)
    {
        // dd('hello');
        $this->payinLog("nxt log");
    
        $this->payinLog('nxt Callback Received', [
            'request_array' => $request->all(),
            'raw_content' => $request->getContent()
        ]);
    }
    
 
 ////////////////////////////////////////////////////////////////////////////////
 
 
 
     public function e2paycallback(Request $request)
    {
        $this->payinLog("e2pay log");
    
        $this->payinLog('e2pay Callback Received', [
            'request_array' => $request->all(),
            'raw_content' => $request->getContent()
        ]);
    
        DB::table('micro_logs')->insert([
            'product_response' => json_encode($request->all()),
            'product_name' => 'E2PAY',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    
        $data = json_decode($request->getContent(), true);
    
        if (!$data) {
            $this->payinLog('Failed to decode E2PAY response', ['input' => $request->getContent()]);
            return response()->json(['status' => false, 'message' => 'Invalid response']);
        }
    
        $payid = $data['orderId']  ?? $data['data']['orderid'] ?? null;
        // $airpayStatus = $data['message'] ?? null;
        $airpayStatus = strtolower($data['message'] ?? '');
        $timestamp = $data['timestamp'] ?? null;
    
        if (!$payid) {
            $this->payinLog('payid missing in E2PAY response', ['response' => $data]);
            return response()->json(['status' => false, 'message' => 'Order ID missing']);
        }
    
        $report = Report::where('mytxnid', $payid)
            ->where('status', 'initiated')
            ->where('product', 'UPI')
            ->first();
    
        if (!$report) {
            $this->payinLog('No report found for payid', ['payid' => $payid]);
            return response()->json(['status' => false, 'message' => 'Report not found']);
        }
    
        $user = User::find($report->user_id);
        $refno = $data['Utr'] ?? null;
    
        // $updateOrder = [
        //     'option2' => $data['decodedResponse']['data']['charge_type'] ?? null,
        //     'option3' => $data['decodedResponse']['data']['ap_securehash'] ?? null,
        // ];
    
        // if ($airpayStatus === 'FAIL') {
        //     $updateOrder['option2'] = $data['decodedResponse']['data']['reason'] ?? null;
        // }
        
        $updateOrder = [
            'option2' => $data['message'] ?? $data['data']['reason'] ?? $data['data']['transaction_reason'] ?? null,
            'option3' => $data['Utr'] ?? null,
        ];
    
        if ($airpayStatus === 'FAIL') {
            $updateOrder['option2'] = $data['message'] ?? $data['decodedResponse']['data']['reason'] ?? $data['decodedResponse']['data']['transaction_reason'] ?? null;
        }
    
        if ($refno) {
            $updateOrder['refno'] = $refno;
        }
    
        $updateOrder['status'] = $airpayStatus === 'success'
            ? 'success'
            : ($airpayStatus === 'FAIL' ? 'failed' : $report->status);
    
        // ✅ Update report first
        $report->update($updateOrder);
    
        $this->payinLog("Report updated", [
            'report_id' => $report->id,
            'update' => $updateOrder
        ]);
    
        /*
        |--------------------------------------------------------------------------
        | 🔥 WALLET UPDATE + DESCRIPTION UPDATE
        |--------------------------------------------------------------------------
        */
    
        if ($airpayStatus === 'success') {
    
            $this->payinLog('Wallet credit started', [
                'user_id' => $user->id,
                'report_id' => $report->id,
                'amount' => $report->amount
            ]);
    
            // Update wallet
            $user->rolling_amount = ($user->rolling_amount ?? 0) + ($report->payin_rolling_amount ?? 0);
            $user->payin_wallet   = ($user->payin_wallet ?? 0) + ($report->payin_amount ?? 0);
            $user->total_charges  = ($user->total_charges ?? 0) + ($report->profit ?? 0);
            $user->save();
    
            // ✅ Update description = Payment counted
            $report->update([
                'description' => 'Payment counted'
            ]);
    
            $this->payinLog('Wallet credit completed', [
                'rolling_amount' => $user->rolling_amount,
                'payin_wallet' => $user->payin_wallet,
                'total_charges' => $user->total_charges,
            ]);
        }
    
        /*
        |--------------------------------------------------------------------------
        | END WALLET UPDATE
        |--------------------------------------------------------------------------
        */
    
        if ($user->payin_callback) {
            $this->payinLog('Calling merchant callback', [
                'callbackurl' => $user->payin_callback,
                'status' => $airpayStatus,
                'txnid' => $report->txnid,
                'mytxnid' => $report->mytxnid,
                'amount' => $report->amount,
                'refno' => $refno,
                'timestamp' => $timestamp
            ]);
    
            $this->merchantCallBackResponse(
                $user->payin_callback,
                $airpayStatus,
                $report->txnid,
                $report->mytxnid,
                $report->amount,
                $refno,
                $timestamp
            );
        }
    
        $this->payinLog('E2PAY callback processing finished');
    
        return response()->json(['status' => true, 'message' => 'E2PAY Ready to work']);
    }   
    
     
    
}
