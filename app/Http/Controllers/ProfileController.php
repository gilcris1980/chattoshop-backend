<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class ProfileController extends Controller
{
    public function show(Request $request)
    {
        return response()->json($request->user());
    }

    public function update(Request $request)
    {
        $user = $request->user();

        $validator = Validator::make($request->all(), [
            'name' => 'required|string|max:255',
            'phone' => 'nullable|string|max:20',
            'address' => 'nullable|string|max:500',
            // Laravel measures file sizes in kilobytes: 10240 KB = 10 MB.
            'avatar' => 'nullable|image|mimes:jpeg,png,jpg,gif|max:10240',
        ], [
            'avatar.max' => 'Profile picture must not exceed 10 MB.',
            'avatar.image' => 'Profile picture must be a valid image file.',
            'avatar.mimes' => 'Profile picture must be a JPEG, PNG, or GIF image.',
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        $user->name = $request->name;
        $user->phone = $request->phone;
        $user->address = $request->address;

        $previousAvatar = null;

        if ($request->hasFile('avatar')) {
            $previousAvatar = $user->avatar;

            try {
                // Upload first so a failed upload never removes the current picture.
                $uploadedFile = cloudinary()->uploadApi()->upload(
                    $request->file('avatar')->getRealPath(),
                    ['folder' => 'avatars']
                );
            } catch (\Exception $e) {
                return response()->json([
                    'error' => $e->getMessage(),
                    'line' => $e->getLine(),
                    'file' => $e->getFile()
                ], 500);
            }

            $user->avatar = $uploadedFile['secure_url'];
        }

        $user->save();

        // Clean up the old Cloudinary asset only after the new upload and the
        // database update have both succeeded. Cleanup is best-effort.
        if ($previousAvatar && str_starts_with($previousAvatar, 'https://res.cloudinary.com/')) {
            try {
                cloudinary()->uploadApi()->destroy($this->extractCloudinaryPublicId($previousAvatar));
            } catch (\Exception $e) {
                report($e);
            }
        }

        return response()->json([
            'message' => 'Profile updated successfully',
            'user' => $user->fresh(),
        ]);
    }
}
