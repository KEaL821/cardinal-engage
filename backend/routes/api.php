<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use App\Models\User;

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