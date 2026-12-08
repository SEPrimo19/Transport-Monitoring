<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * Opening /logout as a plain link used to return a bare "405 Method Not Allowed".
 * It now lands on the sign-in page, and a GET must never end a session.
 */
class LogoutRedirectTest extends TestCase
{
    public function test_get_logout_redirects_to_sign_in_instead_of_405(): void
    {
        $this->get('/logout')->assertRedirect(route('login'));
    }

    public function test_get_logout_does_not_end_the_session(): void
    {
        $this->withSession(['supabase_token' => 'keep-me'])
            ->get('/logout')
            ->assertRedirect(route('login'))
            ->assertSessionHas('supabase_token', 'keep-me');
    }

    public function test_post_logout_still_signs_out(): void
    {
        $this->withSession(['supabase_token' => 'drop-me'])
            ->post('/logout')
            ->assertRedirect(route('login'))
            ->assertSessionMissing('supabase_token');
    }
}
