<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Conversation;
use App\Models\User;
use App\Support\Present;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    public function login(Request $request)
    {
        $data = $request->validate(['email' => 'required|email', 'password' => 'required', 'device' => 'nullable|string|max:120']);
        $user = User::where('email', $data['email'])->first();
        if (! $user || ! Hash::check($data['password'], $user->password)) {
            throw ValidationException::withMessages(['email' => 'That email and password don’t match. Check them and try again.']);
        }
        if (! $user->is_active) {
            throw ValidationException::withMessages(['email' => 'This account was deactivated. Ask a workspace admin to restore it.']);
        }
        $token = $user->createToken($data['device'] ?? substr((string) $request->userAgent(), 0, 120) ?: 'web')->plainTextToken;
        return ['token' => $token, 'user' => Present::user($user)];
    }

    /** Register with an invitation token. The very first account on a fresh install becomes the Owner. */
    public function register(Request $request)
    {
        // only the very first account (the owner) signs up here; everyone else is added by an admin
        abort_unless(User::count() === 0, 403, 'Ask your workspace admin to add you.');
        $data = $request->validate([
            'name' => 'required|string|max:120',
            'email' => 'required|email|max:190|unique:users,email',
            'password' => ['required', Password::min(8)],
        ]);
        $colors = ['#0E7469', '#3F5BD9', '#C2410C', '#9D3FB8', '#0369A1', '#B4235A', '#4D7C0F', '#7C4A1E'];
        $user = User::create([
            'name' => $data['name'], 'email' => $data['email'], 'password' => $data['password'],
            'role' => 'owner', 'avatar_color' => $colors[array_rand($colors)], 'status' => 'online',
        ]);
        Conversation::where('type', 'channel')->where('channel_type', 'company')->where('is_private', false)->get()
            ->each(fn ($c) => $c->members()->syncWithoutDetaching([$user->id]));
        return ['token' => $user->createToken('web')->plainTextToken, 'user' => Present::user($user)];
    }

    public function setupStatus()
    {
        return ['needs_owner' => User::count() === 0];
    }

    public function logout(Request $request)
    {
        $request->user()->currentAccessToken()?->delete();
        return response()->noContent();
    }
}
