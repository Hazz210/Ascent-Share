<?php

namespace App\Http\Controllers\Concerns;

use App\Models\Share;
use Illuminate\Support\Facades\Auth;

trait ChecksShareAccess
{
  /**
   * A non-public share (from a reverse share invite) is only visible to the
   * user who sent the invite, identified by their refresh token cookie.
   */
  private function checkShareAccess(Share $share)
  {
    if (!$share->public) {
      //get token from cookie
      $refreshToken = request()->cookie('refresh_token');

      if (!$refreshToken) {
        return false;
      }
      $user = Auth::setToken($refreshToken)->user();


      if (!$user) {
        return false;
      }
      $allowedUser = $share->invite->user;
      if ($user && $allowedUser && $allowedUser->id == $user->id) {
        return true;
      } else {
        return false;
      }
    }
    return true;
  }
}
