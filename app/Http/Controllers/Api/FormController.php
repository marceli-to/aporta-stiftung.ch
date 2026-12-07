<?php
namespace App\Http\Controllers\Api;

use App\Http\Concerns\MatchesMasterPassword;
use App\Http\Controllers\Controller;
use App\Http\Requests\RegisterAuthRequest;
use App\Http\Requests\SubmitApplicationRequest;
use App\Jobs\ForwardApplicationToBackend;
use App\Support\ApplicationStore;
use App\Support\FormKeys;
use Illuminate\Support\Str;

class FormController extends Controller
{
	use MatchesMasterPassword;

	/**
	 * Password gate. Visitor enters the shared password to unlock the form.
	 * On success the response carries a token that the SPA echoes back on
	 * submit via the X-Form-Token header; SubmitApplicationRequest::authorize()
	 * verifies it so the form cannot be bypassed by hitting the API directly.
	 *
	 * Codes from key.json are single-use: spent codes are refused here, and
	 * the code is spent on the first successful submit (see store()).
	 *
	 * FORM_MASTER_PASSWORD in .env acts as an override that is accepted
	 * here and on submit without consuming an entry from key.json.
	 */
	public function authenticate(RegisterAuthRequest $request, FormKeys $keys)
	{
		$password = $request->input('password');

		if ($this->matchesMasterPassword($password)) {
			return response()->json(['token' => config('form.master_password')]);
		}

		$token = $keys->tokenForPassword($password);
		if ($token !== null) {
			return response()->json(['token' => $token]);
		}

		return response()->json(['error' => 'Unauthorized'], 401);
	}

	/**
	 * Receive the public application form, validate, attach intake metadata,
	 * dispatch the forwarding job, and return immediately. Token validation
	 * happens upstream in SubmitApplicationRequest::authorize().
	 */
	public function store(SubmitApplicationRequest $request, ApplicationStore $store, FormKeys $keys)
	{
		$payload = $request->validated();

		// Spend the personal code. authorize() already checked it, but only
		// the locked consume decides when two submits race with one code.
		if ($request->usesPersonalCode() && !$keys->consume($request->header('X-Form-Token'))) {
			return response()->json(['error' => 'Unauthorized'], 401);
		}

		$payload['submission_id'] = (string) Str::ulid();
		$payload['submitted_meta'] = [
			'ip' => $request->ip(),
			'user_agent' => substr((string) $request->userAgent(), 0, 512),
			'submitted_at' => now()->toIso8601String(),
		];

		// Persist before dispatching so the payload survives even if the queue
		// is unavailable. The job moves the file to forwarded/ or failed/.
		$store->store($payload);

		ForwardApplicationToBackend::dispatch($payload);

		return response()->json([
			'submission_id' => $payload['submission_id'],
		], 200);
	}
}
