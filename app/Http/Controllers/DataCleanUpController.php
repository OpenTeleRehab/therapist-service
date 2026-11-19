<?php

namespace App\Http\Controllers;

use App\Jobs\ApplyUserMfaSetting;
use App\Jobs\ProcessUserDeletion;
use App\Models\User;
use Illuminate\Http\Request;

class DataCleanUpController extends Controller
{
    /**
     * Delete all therapist users belonging to a specific entity.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function deleteUsersByEntity(Request $request)
    {
        $validatedData = $request->validate([
            'entity_name' => 'required|in:country,region,province,rehab_service,phc_service',
            'entity_id' => 'required|integer',
        ]);

        $entityName = $validatedData['entity_name'];
        $entityId = $validatedData['entity_id'];

        ProcessUserDeletion::dispatch($entityName, $entityId);

        return response()->json([
            'message' => "Deletion job for therapist users in {$entityName} {$entityId} has been queued."
        ]);
    }

    /**
     * Count all therapist users belonging to a specific entity.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function countUsersByEntity(Request $request)
    {
        $validatedData = $request->validate([
            'entity_name' => 'required|in:country,region,province,rehab_service,phc_service',
            'entity_id' => 'required|integer',
            'user_type' => 'required|in:therapist,phc_worker'
        ]);

        $entityName = $validatedData['entity_name'];
        $entityId = $validatedData['entity_id'];

        $entityColumnMap = [
            'country' => 'country_id',
            'region' => 'region_id',
            'province' => 'province_id',
            'rehab_service' => 'clinic_id',
            'phc_service' => 'phc_service_id',
        ];

        $column = $entityColumnMap[$entityName];

        $userCount = User::where($column, $entityId)->where('type', $validatedData['user_type'])->count();

        return response()->json(['data' => $userCount]);
    }

    /**
     * Bulk update users belonging to a specific entity.
     *
     * - province: sets region_id on users of the province.
     * - rehab_service / phc_service: sets region_id and province_id.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function updateUsersByEntity(Request $request)
    {
        $validatedData = $request->validate([
            'entity_name' => 'required|in:province,rehab_service,phc_service',
            'entity_id' => 'required|integer',
            'region_id' => 'nullable|integer',
            'province_id' => 'nullable|integer',
        ]);

        $entityName = $validatedData['entity_name'];

        $entityColumnMap = [
            'province' => 'province_id',
            'rehab_service' => 'clinic_id',
            'phc_service' => 'phc_service_id',
        ];

        $column = $entityColumnMap[$entityName];

        $updateData = [];

        if (isset($validatedData['region_id'])) {
            $updateData['region_id'] = $validatedData['region_id'];
        }

        if ($entityName !== 'province' && isset($validatedData['province_id'])) {
            $updateData['province_id'] = $validatedData['province_id'];
        }

        if (empty($updateData)) {
            return response()->json(['message' => 'No data to update.'], 422);
        }

        User::where($column, $validatedData['entity_id'])->update($updateData);

        // The users' location changed, re-apply the MFA setting that matches it.
        $userIds = User::where($column, $validatedData['entity_id'])->pluck('id')->all();

        ApplyUserMfaSetting::dispatchIf(!empty($userIds), $userIds);

        return response()->json(['message' => 'Users updated successfully.']);
    }
}
