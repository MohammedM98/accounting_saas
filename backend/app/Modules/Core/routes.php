<?php

use App\Modules\Core\Http\Controllers\AccountController;
use App\Modules\Core\Http\Controllers\AuditLogController;
use App\Modules\Core\Http\Controllers\BranchController;
use App\Modules\Core\Http\Controllers\DocumentSequenceController;
use App\Modules\Core\Http\Controllers\EmailVerificationController;
use App\Modules\Core\Http\Controllers\LogoController;
use App\Modules\Core\Http\Controllers\MeController;
use App\Modules\Core\Http\Controllers\MySessionsController;
use App\Modules\Core\Http\Controllers\PasswordResetController;
use App\Modules\Core\Http\Controllers\RegisterController;
use App\Modules\Core\Http\Controllers\RoleController;
use App\Modules\Core\Http\Controllers\SessionController;
use App\Modules\Core\Http\Controllers\SettingsController;
use App\Modules\Core\Http\Controllers\TwoFactorChallengeController;
use App\Modules\Core\Http\Controllers\TwoFactorController;
use App\Modules\Core\Http\Controllers\UserController;
use App\Modules\Core\Models\Branch;
use App\Modules\Core\Models\User;
use App\Support\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Route;

/*
| The Core module's /api/v1 routes, loaded inside the group of routes/api.php: sign-in, the
| company and the user.
*/

Route::post('register', RegisterController::class)->middleware('throttle:register');
Route::post('login', [SessionController::class, 'store'])->middleware('throttle:login');
// Public (SB-01): the reset link (S1-03) and the reset (S1-04), on one limiter with two keys.
Route::post('forgot-password', [PasswordResetController::class, 'forgot'])->middleware('throttle:forgot-password');
Route::post('reset-password', [PasswordResetController::class, 'reset'])->middleware('throttle:forgot-password');
// Public (SB-01) with the pending sign-in of login (S1-05); the code counts per user (SB-05, decision 49).
Route::post('two-factor-challenge', TwoFactorChallengeController::class)->middleware('throttle:two-factor');
Route::post('logout', [SessionController::class, 'destroy']);
Route::get('me', MeController::class);
// The user's own account (S1-07). Separate routes, so V-33 (PK-10) can let the password and the
// sessions through in a read-only company and refuse the profile (owner's decision 3).
Route::put('me', [AccountController::class, 'update']);
Route::put('me/password', [AccountController::class, 'password']);
Route::get('me/sessions', [MySessionsController::class, 'index']);
Route::delete('me/sessions', [MySessionsController::class, 'destroyOthers']);
Route::delete('me/sessions/{id}', [MySessionsController::class, 'destroy']);
Route::post('me/two-factor', [TwoFactorController::class, 'store']);
Route::post('me/two-factor/confirm', [TwoFactorController::class, 'confirm'])->middleware('throttle:two-factor');
Route::post('me/two-factor/recovery-codes', [TwoFactorController::class, 'recoveryCodes']);
Route::delete('me/two-factor', [TwoFactorController::class, 'destroy']);
Route::get('roles', [RoleController::class, 'index']);
// A {user} is read inside the company. The platform owner has none and holds no company ability:
// 403, before the binding would read users without a company (MissingTenant, a 500).
Route::bind('user', fn (string $id) => app(TenantContext::class)->has()
    ? User::query()->findOrFail($id)
    : throw new AuthorizationException);
Route::get('users', [UserController::class, 'index']);
Route::post('users', [UserController::class, 'store']);
Route::get('users/{user}', [UserController::class, 'show']);
Route::put('users/{user}', [UserController::class, 'update']);
Route::post('users/{user}/deactivate', [UserController::class, 'deactivate']);
Route::post('users/{user}/activate', [UserController::class, 'activate']);
Route::delete('users/{user}/two-factor', [UserController::class, 'resetTwoFactor']);
// The company settings of S1-12 (PK-03).
Route::get('settings', [SettingsController::class, 'show']);
Route::put('settings', [SettingsController::class, 'update']);
// The logo of S1-12, served only here, to the users of the company (screens S1, point 19).
Route::post('settings/logo', [LogoController::class, 'store']);
Route::get('settings/logo', [LogoController::class, 'show']);
Route::delete('settings/logo', [LogoController::class, 'destroy']);
// The numbering of S1-12, read-only (screens S1, point 14).
Route::get('document-sequences', [DocumentSequenceController::class, 'index']);
// The branches of S1-11 (PK-03). A {branch} is read inside the company; the platform owner gets 403, as for {user}.
Route::bind('branch', fn (string $id) => app(TenantContext::class)->has()
    ? Branch::query()->findOrFail($id)
    : throw new AuthorizationException);
Route::get('branches', [BranchController::class, 'index']);
Route::post('branches', [BranchController::class, 'store']);
Route::put('branches/{branch}', [BranchController::class, 'update']);
Route::post('branches/{branch}/make-default', [BranchController::class, 'makeDefault']);
Route::post('branches/{branch}/deactivate', [BranchController::class, 'deactivate']);
Route::post('branches/{branch}/activate', [BranchController::class, 'activate']);
Route::delete('branches/{branch}', [BranchController::class, 'destroy']);
// The audit log of S1-13, read-only: no PUT, PATCH or DELETE route (R-11).
Route::get('audit-logs', [AuditLogController::class, 'index']);
Route::post('email/verification-notification', [EmailVerificationController::class, 'resend'])->middleware('throttle:verification');
// Public (SB-01) and signed: the link of the VerifyEmail notification, valid 60 minutes. The
// controller checks the signature, so a bad link redirects instead of answering 403 (decision 46).
Route::get('email/verify/{id}/{hash}', [EmailVerificationController::class, 'verify'])
    ->name('verification.verify');
