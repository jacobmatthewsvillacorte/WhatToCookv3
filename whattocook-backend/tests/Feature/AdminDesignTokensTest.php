<?php

namespace Tests\Feature;

use Tests\TestCase;

class AdminDesignTokensTest extends TestCase
{
    public function test_admin_tokens_match_the_user_app_design_tokens(): void
    {
        $scss = base_path('../frontend/src/theme/variables.scss');
        if (! is_file($scss)) {
            $this->markTestSkipped('Frontend source is not available next to the backend.');
        }

        $source = file_get_contents($scss);
        $generated = file_get_contents(public_path('css/wtc-tokens.css'));
        $cut = strpos($source, 'body.ion-palette-dark');
        $light = substr($source, 0, $cut);
        $dark = substr($source, $cut);

        foreach ([$light, $dark] as $block) {
            preg_match_all('/^\s*(--wtc-[a-z0-9-]+)\s*:\s*([^;]+);/m', $block, $matches, PREG_SET_ORDER);
            $this->assertNotEmpty($matches);

            foreach ($matches as [, $name, $value]) {
                $this->assertStringContainsString("{$name}: ".trim($value).';', $generated, "{$name} drifted. Run: node scripts/sync-admin-tokens.mjs");
            }
        }
    }

    public function test_admin_pages_use_the_shared_stylesheets_and_no_inline_style_block(): void
    {
        $this->get(route('admin.login'))
            ->assertOk()
            ->assertSee('css/wtc-tokens.css', false)
            ->assertSee('css/admin.css', false)
            ->assertDontSee('<style>', false);
    }
}
