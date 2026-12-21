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

    $token = $user->createToken('cardinal-engage-token')->plainTextToken;

    return response()->json([
        'message' => 'Login successful',
        'token' => $token,
        'user' => [
            'user_id' => $user->user_id,
            'role_id' => $user->role_id,
            'full_name' => $user->full_name,
            'mapua_id' => $user->mapua_id,
            'institutional_email' => $user->institutional_email,
        ],
    ]);
});

Route::middleware('auth:sanctum')->group(function () {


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

Route::post('/filings', function (Request $request) {
    $data = $request->validate([
        'organization_id' => 'required|integer',
        'activity_type_id' => 'required|integer',
        'created_by_user_id' => 'required|integer',
        'event_title' => 'required|string|max:255',
        'event_datetime' => 'required|date',
        'venue' => 'required|string|max:255',
        'objectives' => 'nullable|string',
        'expected_attendees' => 'required|integer|min:1',
        'budget_amount' => 'required|numeric|min:0',
        'current_status' => 'nullable|in:Draft,Pending Review',
    ]);

    $status = $data['current_status'] ?? 'Draft';

    // Generate next reference number (e.g., ACT-2026-089)
    $nextNumber = (DB::table('activity_filing')->max('filing_id') ?? 0) + 1;
    $referenceNo = 'ACT-2026-' . str_pad($nextNumber, 3, '0', STR_PAD_LEFT);

    $filingId = DB::table('activity_filing')->insertGetId([
        'organization_id' => $data['organization_id'],
        'activity_type_id' => $data['activity_type_id'],
        'created_by_user_id' => $data['created_by_user_id'],
        'event_title' => $data['event_title'],
        'event_datetime' => $data['event_datetime'],
        'venue' => $data['venue'],
        'objectives' => $data['objectives'] ?? null,
        'expected_attendees' => $data['expected_attendees'],
        'budget_amount' => $data['budget_amount'],
        'current_status' => $status,
        'filing_reference_no' => $referenceNo,
        'created_at' => now(),
        'submitted_at' => $status === 'Pending Review' ? now() : null,
    ]);

    // Copy active checklist items for this activity type into filing_requirement
    $checklistItems = DB::table('checklist_item')
        ->where('activity_type_id', $data['activity_type_id'])
        ->where('is_active', 1)
        ->get();

    foreach ($checklistItems as $item) {
        DB::table('filing_requirement')->insert([
            'filing_id' => $filingId,
            'checklist_item_id' => $item->checklist_item_id,
            'document_label_snapshot' => $item->item_label,
            'is_required' => $item->is_required,
        ]);
    }

    return response()->json([
        'message' => 'Filing created successfully.',
        'filing_id' => $filingId,
        'filing_reference_no' => $referenceNo,
        'current_status' => $status,
        'requirements_created' => $checklistItems->count(),
    ], 201);
});

Route::post('/filings/{id}/review', function (Request $request, $id) {
    $data = $request->validate([
        'reviewer_user_id' => 'required|integer',
        'decision' => 'required|in:Approved,Returned for Revision',
        'remarks' => 'nullable|string',
        'flagged_requirement_id' => 'nullable|integer',
    ]);

    $filing = DB::table('activity_filing')->where('filing_id', $id)->first();

    if (!$filing) {
        return response()->json([
            'message' => 'Filing not found.',
        ], 404);
    }

    $previousStatus = $filing->current_status;

    $reviewId = DB::table('filing_review')->insertGetId([
        'reviewer_user_id' => $data['reviewer_user_id'],
        'filing_id' => $id,
        'flagged_requirement_id' => $data['flagged_requirement_id'] ?? null,
        'decision' => $data['decision'],
        'remarks' => $data['remarks'] ?? null,
        'decided_at' => now(),
    ]);

    DB::table('activity_filing')
        ->where('filing_id', $id)
        ->update([
            'current_status' => $data['decision'],
        ]);

    DB::table('filing_history')->insert([
        'filing_id' => $id,
        'changed_by_user_id' => $data['reviewer_user_id'],
        'event_title' => $filing->event_title,
        'event_datetime' => $filing->event_datetime,
        'current_status' => $data['decision'],
    ]);

    return response()->json([
        'message' => 'Review recorded successfully.',
        'review_id' => $reviewId,
        'filing_id' => (int) $id,
        'previous_status' => $previousStatus,
        'new_status' => $data['decision'],
    ], 201);
});

Route::post('/filings/{id}/attachments', function (Request $request, $id) {
    $data = $request->validate([
        'filing_requirement_id' => 'required|integer',
        'uploaded_by_user_id' => 'required|integer',
        'file' => 'required|file|mimes:pdf,jpg,jpeg,png|max:10240', // max 10 MB
    ]);

    $requirement = DB::table('filing_requirement')
        ->where('filing_requirement_id', $data['filing_requirement_id'])
        ->where('filing_id', $id)
        ->first();

    if (!$requirement) {
        return response()->json([
            'message' => 'Filing requirement not found for this filing.',
        ], 404);
    }

    $uploadedFile = $request->file('file');
    $originalName = $uploadedFile->getClientOriginalName();
    $extension = strtoupper($uploadedFile->getClientOriginalExtension());
    $sizeBytes = $uploadedFile->getSize();

    // Determine next version number for this requirement
    $latestVersion = DB::table('attachment')
        ->where('filing_requirement_id', $data['filing_requirement_id'])
        ->max('version_no') ?? 0;
    $nextVersion = $latestVersion + 1;

    // Store file in backend/storage/app/public/uploads/filings/{id}/
    $storedPath = $uploadedFile->storeAs(
        "uploads/filings/{$id}",
        "v{$nextVersion}_{$originalName}",
        'public'
    );

    // Mark any previous attachments for this requirement as not current
    DB::table('attachment')
        ->where('filing_requirement_id', $data['filing_requirement_id'])
        ->update(['is_current' => 0]);

    $attachmentId = DB::table('attachment')->insertGetId([
        'filing_requirement_id' => $data['filing_requirement_id'],
        'uploaded_by_user_id' => $data['uploaded_by_user_id'],
        'version_no' => $nextVersion,
        'file_name' => $originalName,
        'file_path' => '/storage/' . $storedPath,
        'file_format' => $extension,
        'file_size_bytes' => $sizeBytes,
        'uploaded_at' => now(),
        'is_current' => 1,
    ]);

    return response()->json([
        'message' => 'Attachment uploaded successfully.',
        'attachment_id' => $attachmentId,
        'filing_id' => (int) $id,
        'filing_requirement_id' => (int) $data['filing_requirement_id'],
        'version_no' => $nextVersion,
        'file_name' => $originalName,
        'file_path' => '/storage/' . $storedPath,
    ], 201);
});
});