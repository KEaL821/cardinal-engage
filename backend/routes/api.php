<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use App\Models\User;
use Illuminate\Support\Facades\DB;

Route::get('/user', function (Request $request) {
    return $request->user();
})->middleware('auth:sanctum');

Route::post('/login', function (Request $request) {
    $request->validate([
        'institutional_email' => 'required|email',
        'password' => 'required|string',
    ]);

    $user = User::where('institutional_email', $request->institutional_email)->first();

    if (!$user || !Hash::check($request->password, $user->password_hash)) {
        return response()->json([
            'message' => 'Invalid email or password.',
        ], 401);
    }

    return response()->json([
        'message' => 'Login successful',
        'user' => [
            'user_id' => $user->user_id,
            'role_id' => $user->role_id,
            'full_name' => $user->full_name,
            'mapua_id' => $user->mapua_id,
            'institutional_email' => $user->institutional_email,
        ],
    ]);
});

Route::get('/organizations', function () {
    $organizations = DB::table('organization')->get();

    return response()->json($organizations);
});

Route::get('/activity-types', function () {
    $types = DB::table('activity_type')
        ->where('is_active', 1)
        ->get();

    foreach ($types as $type) {
        $type->checklist_items = DB::table('checklist_item')
            ->where('activity_type_id', $type->activity_type_id)
            ->where('is_active', 1)
            ->get();
    }

    return response()->json($types);
});

Route::get('/filings', function () {
    $filings = DB::table('activity_filing as af')
        ->join('organization as o', 'af.organization_id', '=', 'o.organization_id')
        ->join('activity_type as at', 'af.activity_type_id', '=', 'at.activity_type_id')
        ->join('user as u', 'af.created_by_user_id', '=', 'u.user_id')
        ->select(
            'af.*',
            'o.organization_name',
            'at.type_name',
            'u.full_name as submitted_by'
        )
        ->orderByDesc('af.created_at')
        ->get();

    return response()->json($filings);
});

Route::get('/filings/{id}', function ($id) {
    $filing = DB::table('activity_filing as af')
        ->join('organization as o', 'af.organization_id', '=', 'o.organization_id')
        ->join('activity_type as at', 'af.activity_type_id', '=', 'at.activity_type_id')
        ->join('user as u', 'af.created_by_user_id', '=', 'u.user_id')
        ->select(
            'af.*',
            'o.organization_name',
            'at.type_name',
            'u.full_name as submitted_by'
        )
        ->where('af.filing_id', $id)
        ->first();

    if (!$filing) {
        return response()->json([
            'message' => 'Filing not found.',
        ], 404);
    }

    $requirements = DB::table('filing_requirement')
        ->where('filing_id', $id)
        ->get();

    foreach ($requirements as $req) {
        $req->attachments = DB::table('attachment')
            ->where('filing_requirement_id', $req->filing_requirement_id)
            ->orderByDesc('version_no')
            ->get();
    }

    $reviews = DB::table('filing_review as fr')
        ->join('user as u', 'fr.reviewer_user_id', '=', 'u.user_id')
        ->select('fr.*', 'u.full_name as reviewer_name')
        ->where('fr.filing_id', $id)
        ->orderByDesc('fr.decided_at')
        ->get();

    $filing->requirements = $requirements;
    $filing->reviews = $reviews;

    return response()->json($filing);
});