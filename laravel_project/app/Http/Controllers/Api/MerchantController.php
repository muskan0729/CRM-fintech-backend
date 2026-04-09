<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\User;
use App\Models\Report;
use App\Models\Credential;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;
use Illuminate\Support\Facades\Session;
use App\Models\Otp;
use App\Models\VideoKycSession;
use Illuminate\Support\Str;


class MerchantController extends Controller
{


        function updateMerchantKyc(Request $request)
        {
            try {
                $validatedData = $request->validate([
                    'id'                => 'required|exists:users,id',
                    'scheme_id'         => 'nullable|integer',
                    'credentials_id'    => 'nullable|integer',
                    'payin_at_onboard'  => 'nullable|string',
                    'payout_at_onboard' => 'nullable|string',
                    'reject'            => 'nullable|boolean', // NEW: Reject flag
                ]);

                // Fetch merchant
                $merchant = User::findOrFail($validatedData['id']);

                // ❌ Stop if pre-KYC is not completed
                if ((int) $merchant->pre_kyc !== 1) {
                    return response()->json([
                        'message' => 'Pre-KYC not completed. Cannot approve/reject KYC.',
                    ], 400);
                }

                // Remove id and reject from validated data so it doesn't get updated
                unset($validatedData['id'], $validatedData['reject']);

                // Update merchant fields
                $merchant->update($validatedData);

                // ✅ Handle approve or reject
                if (!empty($request->reject) && $request->reject == true) {
                    $merchant->kyc = 0;          // Not approved
                    $merchant->kyc_rejected = 1;   // Mark as rejected
                    $merchant->save();

                    return response()->json([
                        'message'  => 'KYC rejected successfully',
                        'merchant' => $merchant,
                    ], 200);
                } else {
                    $merchant->kyc = 1;          // Approve
                    $merchant->kyc_rejected = 0;   // Clear rejected flag if any
                    $merchant->save();

                    return response()->json([
                        'message'  => 'KYC approved successfully',
                        'merchant' => $merchant,
                    ], 200);
                }

            } catch (\Illuminate\Validation\ValidationException $e) {
                return response()->json([
                    'error_code' => 422,
                    'message'    => 'Validation failed',
                    'errors'     => $e->errors(),
                ], 422);
            }
        }

        public function storeMerchant(Request $request)
        {
            try {
                // ✅ Validation (combined)
                $validatedData = $request->validate([
                    'name'                  => 'required|string|max:255',
                    'email'                 => 'required|email|unique:users,email',
                    'mobile_no'             => 'required|string|max:15|unique:users,mobile_no',
                    'password'              => 'nullable|string|min:6',

                    'business_mcc'          => 'nullable|string|max:50',
                    'company_type'          => 'nullable|string',
                    'company_pan_no'        => 'nullable|string|max:20',
                    'company_gst_no'        => 'nullable|string|max:20',
                    'cin_llpin'             => 'nullable|string|max:50',
                    'date_of_incorporation' => 'nullable|date',

                    'account_holder_name'   => 'nullable|string|max:255',
                    'bank_account_no'       => 'nullable|string|max:50',
                    'ifsc_code'             => 'nullable|string|max:20',

                    'address'               => 'nullable|string|max:255',
                    'city'                  => 'nullable|string|max:100',
                    'district'              => 'nullable|string|max:100',
                    'state'                 => 'nullable|string|max:100',
                    'pin_code'              => 'nullable|string|max:10',
                    'website_url'           => 'nullable|url|max:255',

                    // Files
                    'company_pan_no_doc'    => 'nullable|file',
                    'company_gst_no_doc'    => 'nullable|file',
                    'cancel_cheque_doc'     => 'nullable|file',
                    'video_kyc'             => 'nullable|file|mimetypes:video/*',

                    // Directors
                    'director_info'         => 'nullable|array',
                    'director_info.*.director_name'      => 'nullable:director_info|string|max:255',
                    'director_info.*.director_pan_no'    => 'nullable:director_info|string|max:20',
                    'director_info.*.director_aadhar_no' => 'nullable:director_info|string|max:20',
                    'director_info.*.director_gender'    => 'nullable:director_info|in:male,female,other',
                    'director_info.*.director_dob'       => 'nullable:director_info|date',
                    'director_info.*.user_pan_doc'       => 'nullable|file',
                    'director_info.*.user_addhar_doc'    => 'nullable|file',
                ]);

                // ✅ Password default = mobile_no
                $validatedData['password'] = bcrypt(
                    $validatedData['password'] ?? $validatedData['mobile_no']
                );

                // ✅ Handle main file uploads
                $fileFields = [
                    'company_pan_no_doc' => 'company_pan_docs',
                    'company_gst_no_doc' => 'company_gst_docs',
                    'cancel_cheque_doc'  => 'cancel_cheque_docs',
                ];

                foreach ($fileFields as $field => $folder) {
                    if ($request->hasFile($field)) {
                        $path = $request->file($field)->store($folder, 'public');
                        $validatedData[$field] = $path;
                    }
                }

                // ✅ Handle video KYC
                if ($request->hasFile('video_kyc')) {
                    $validatedData['video_kyc'] = $request->file('video_kyc')
                        ->store('video_kyc', 'public');
                }

                // ✅ Handle directors
                $directors = [];
                if (!empty($validatedData['director_info'])) {
                    foreach ($validatedData['director_info'] as $index => $director) {

                        if ($request->hasFile("director_info.$index.user_pan_doc")) {
                            $director['user_pan_doc'] = $request->file("director_info.$index.user_pan_doc")
                                ->store('director_pan_docs', 'public');
                        }

                        if ($request->hasFile("director_info.$index.user_addhar_doc")) {
                            $director['user_addhar_doc'] = $request->file("director_info.$index.user_addhar_doc")
                                ->store('director_aadhar_docs', 'public');
                        }

                        $directors[] = $director;
                    }
                }

                $validatedData['director_info'] = $directors;

                $mid = 'M' . Str::random(6);
                $validatedData['mid'] = $mid;

                // ✅ Create merchant
                $merchant = User::create($validatedData);

                // ✅ Mark KYC done
                $merchant->pre_kyc = 1;
                $merchant->save();

                return response()->json([
                    'status'  => 'success',
                    'message'  => 'Merchant created + KYC completed',
                    'merchant' => $merchant
                ], 201);

            } catch (\Illuminate\Validation\ValidationException $e) {
                return response()->json([
                    'error_code' => 422,
                    'message'    => 'Validation failed',
                    'errors'     => $e->errors()
                ], 422);
            }
        }

  
  
  }
  

