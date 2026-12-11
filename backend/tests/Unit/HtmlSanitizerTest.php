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

    public function test_input_without_type_is_forced_to_disabled_checkbox(): void
    {
        // No type attribute defaults to a live text field in browsers:
        // credential-phishing markup in the admin moderation preview.
        $out = HtmlSanitizer::clean(
            '<p>Session expired — re-enter your password:</p>'
            .'<input style="width:300px;height:40px"><input checked>'
            .'<input type="password"><input type="text">'
        );

        $this->assertSame(4, substr_count($out, 'type="checkbox"'));
        $this->assertSame(4, substr_count($out, 'disabled'));
        $this->assertStringNotContainsString('type="password"', $out);
        $this->assertStringNotContainsString('type="text"', $out);
    }

    public function test_processing_instructions_are_dropped(): void
    {
        $out = HtmlSanitizer::clean('<?php echo 1; ?><p>hi</p>');

        $this->assertStringNotContainsString('<?php', $out);
        $this->assertStringContainsString('<p>hi</p>', $out);
    }
}
