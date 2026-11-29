<?php

namespace App\Actions\Fortify;

use App\Concerns\PasswordValidationRules;
use App\Concerns\ProfileValidationRules;
use App\Mail\WelcomeMail;
use App\Models\User;
use App\Services\GoogleAnalytics;
use App\Support\Edm\Consent;
use App\Support\Mailer;
use App\Support\PlatformAlert;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Validator;
use Laravel\Fortify\Contracts\CreatesNewUsers;
use Spatie\Permission\Models\Role;

class CreateNewUser implements CreatesNewUsers
{
    use PasswordValidationRules, ProfileValidationRules;

    /**
     * Validate and create a newly registered user.
     *
     * @param  array<string, string>  $input
     */
    public function create(array $input): User
    {
        Validator::make($input, [
            ...$this->profileRules(),
            'password' => $this->passwordRules(),
            'consent' => ['accepted'],
            // Optional, separate from the required terms consent above.
            'marketing_opt_in' => ['nullable', 'boolean'],
        ], [
            'consent.accepted' => 'Please agree to the terms to continue.',
            'email.unique' => 'You already have a DropRSVP account with this email — please sign in instead.',
        ])->validate();

        $user = User::create([
            'name' => $input['name'],
            'email' => $input['email'],
            'password' => $input['password'],
        ]);

        // Public sign-up = a free attendee account. They can subscribe to Premium
        // once logged in; hosting/selling is the separate "Register as a vendor"
        // flow (/get-started) which grants the organizer role instead.
        $user->assignRole(Role::firstOrCreate(['name' => 'buyer', 'guard_name' => 'web']));

        // Only when they ticked it. The switch starts OFF, unlike the terms one.
        if (! empty($input['marketing_opt_in'])) {
            Consent::grant($user->email, 'register', $user, null, request()->ip());
        }

        // Warm welcome (deferred, non-fatal — a mail hiccup must not block sign-up).
        Mailer::defer($user->email, new WelcomeMail($user));

        // The finish line of the sign-up funnel, for Google Analytics.
        app(GoogleAnalytics::class)->signUp(request(), 'email', 'attendee');

        // ...and tell our side. Previously only the new user heard about it.
        PlatformAlert::raise(
            type: 'user',
            title: 'New attendee signed up',
            body: $user->name.' created an account.',
            url: '/admin/users/'.$user->id,
            details: ['Name' => $user->name, 'Email' => $user->email],
        );

        return $user;
    }
}
