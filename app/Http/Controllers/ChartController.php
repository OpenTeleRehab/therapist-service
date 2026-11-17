<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Http\Request;
use OpenApi\Spec as OA;

class ChartController extends Controller
{
    /**
     * @return array
     */
    #[OA\Operation\Get(
        path: '/api/chart/get-data-for-global-admin',
        tags: ['Chart Data'],
        summary: 'Get data for global admin',
        operationId: 'getDataForGlobalAdmin',
        security: [new OA\Security\Requirement(scheme: 'oauth2_security')],
        responses: [
            new OA\Response(response: '200', description: 'successful operation'),
            new OA\Response(response: 400, description: 'Bad request'),
            new OA\Response(response: 404, description: 'Resource Not Found'),
            new OA\Response(response: 401, description: 'Authentication is required'),
        ],
    )]
    public function getDataForGlobalAdmin()
    {
        $therapistTotal = User::where('enabled', '=', 1)->count();
        $therapistsByCountry = DB::table('users')
            ->select(DB::raw('
                country_id,
                COUNT(*) AS total
            '))
            ->where('enabled', '=', 1)
            ->groupBy('country_id')
            ->get();

        $data = [
            'therapistTotal' => $therapistTotal,
            'therapistsByCountry' => $therapistsByCountry,
        ];

        return ['success' => true, 'data' => $data];
    }

    /**
     * @param \Illuminate\Http\Request $request
     * @return array
     */
    #[OA\Operation\Get(
        path: '/api/chart/get-data-for-country-admin',
        tags: ['Chart Data'],
        summary: 'Get data for country admin',
        operationId: 'getDataForCountryAdmin',
        security: [new OA\Security\Requirement(scheme: 'oauth2_security')],
        parameters: [
            new OA\Parameter(
                name: 'country_id',
                in: 'query',
                description: 'Country id',
                required: true,
                schema: new OA\Schema(type: 'integer'),
            ),
        ],
        responses: [
            new OA\Response(response: '200', description: 'successful operation'),
            new OA\Response(response: 400, description: 'Bad request'),
            new OA\Response(response: 404, description: 'Resource Not Found'),
            new OA\Response(response: 401, description: 'Authentication is required'),
        ],
    )]
    public function getDataForCountryAdmin(Request $request)
    {
        $country_id = $request->input('country_id');
        $therapistTotal = User::where('country_id', $country_id)->where('enabled', '=', 1)->count();
        $therapistsByClinic = DB::table('users')
            ->select(DB::raw('
                clinic_id,
                COUNT(*) AS total
            '))
            ->where('country_id', $country_id)
            ->where('enabled', '=', 1)
            ->groupBy('clinic_id')
            ->get();

        return [
            'therapistTotal' => $therapistTotal,
            'therapistsByClinic' => $therapistsByClinic,
        ];
    }

    /**
     * @param \Illuminate\Http\Request $request
     * @return array
     */
    #[OA\Operation\Get(
        path: '/api/chart/get-data-for-clinic-admin',
        tags: ['Chart Data'],
        summary: 'Get data for clinic admin',
        operationId: 'getDataForClinicAdmin',
        security: [new OA\Security\Requirement(scheme: 'oauth2_security')],
        parameters: [
            new OA\Parameter(
                name: 'clinic_id',
                in: 'query',
                description: 'Clinic id',
                required: true,
                schema: new OA\Schema(type: 'integer'),
            ),
        ],
        responses: [
            new OA\Response(response: '200', description: 'successful operation'),
            new OA\Response(response: 400, description: 'Bad request'),
            new OA\Response(response: 404, description: 'Resource Not Found'),
            new OA\Response(response: 401, description: 'Authentication is required'),
        ],
    )]
    public function getDataForClinicAdmin(Request $request)
    {
        $clinicId = $request->input('clinic_id');
        $therapistTotal = User::where('clinic_id', $clinicId)
            ->activeOrNeverLoginUser()
            ->count();
        return [
            'therapistTotal' => $therapistTotal
        ];
    }
}
