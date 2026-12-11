<?php

namespace Tests\Unit;

use App\Support\HtmlSanitizer;
use PHPUnit\Framework\TestCase;

class HtmlSanitizerTest extends TestCase
{
    public function test_strips_scripts_and_event_handlers(): void
    {
        $this->assertSame(
            '<p>hi</p>',
            HtmlSanitizer::clean('<p onclick="alert(1)">hi<script>alert(2)</script></p>')
        );
    }

    public function test_strips_javascript_urls_but_keeps_https(): void
    {
        $out = HtmlSanitizer::clean(
            '<a href="javascript:alert(1)">x</a> <a href="https://example.com">ok</a>'
        );

        $this->assertStringNotContainsString('javascript:', $out);
        $this->assertStringContainsString('href="https://example.com"', $out);
    }

    public function test_strips_img_event_handlers_and_svg(): void
    {
        $out = HtmlSanitizer::clean('<img src="x" onerror="alert(1)"><svg onload="alert(2)"></svg>');

        $this->assertStringNotContainsString('onerror', $out);
        $this->assertStringNotContainsString('<svg', $out);
    }

    public function test_keeps_checklist_and_formatting_markup(): void
    {
        $html = '<div style="display:flex;gap:8px"><input type="checkbox" checked><span>Task</span></div>'
            .'<p>ঢাকা <strong>bold</strong></p>';

        $out = HtmlSanitizer::clean($html);

        $this->assertStringContainsString('type="checkbox"', $out);
        $this->assertStringContainsString('<strong>bold</strong>', $out);
        $this->assertStringContainsString('ঢাকা', $out);
    }
}
