<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\InteractsWithRolesAndUsers;
use Tests\TestCase;

/** 每個網頁回應都帶基本安全標頭，而且不影響相機掃描與本站自己的 iframe 彈出視窗。 */
class SecurityHeadersTest extends TestCase
{
    use RefreshDatabase;
    use InteractsWithRolesAndUsers;

    public function test_pages_carry_basic_security_headers(): void
    {
        foreach (['/login', '/forgot-password'] as $path) {
            $this->get($path)
                ->assertHeader('X-Frame-Options', 'SAMEORIGIN')
                ->assertHeader('X-Content-Type-Options', 'nosniff')
                ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin')
                ->assertHeader('Permissions-Policy', 'camera=(self), microphone=(), geolocation=()');
        }

        $this->actingAs($this->loginAsAnyUser())->get(route('dashboard'))->assertHeader('X-Frame-Options', 'SAMEORIGIN');
    }

    // 登出後按「上一頁」不能看到剛才的畫面：登入後的回應要叫瀏覽器不要保存（no-store）；沒登入的頁面不需要。
    public function test_signed_in_pages_are_not_stored_by_the_browser(): void
    {
        $this->assertStringNotContainsString('no-store', (string) $this->get('/login')->headers->get('Cache-Control'));

        $this->actingAs($this->loginAsAnyUser());
        foreach ([route('dashboard'), route('users.index'), route('devices.index')] as $url) {
            $response = $this->get($url)->assertOk();
            $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'), $url);
        }
    }

    public function test_hsts_only_on_https(): void
    {
        $this->get('/login')->assertHeaderMissing('Strict-Transport-Security');
        $this->get('https://localhost/login')->assertHeader('Strict-Transport-Security');
    }
}
