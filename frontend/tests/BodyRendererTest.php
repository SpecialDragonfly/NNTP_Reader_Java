<?php

declare(strict_types=1);

namespace Reader\Tests;

use PHPUnit\Framework\TestCase;
use Reader\BodyRenderer;

final class BodyRendererTest extends TestCase
{
    public function testEscapesEverything(): void
    {
        $html = BodyRenderer::render("<script>alert('x')</script> & \"q\"");
        self::assertStringNotContainsString('<script>', $html);
        self::assertStringContainsString('&lt;script&gt;alert(&apos;x&apos;)&lt;/script&gt; &amp; &quot;q&quot;', $html);
        self::assertStringStartsWith('<pre class="body">', $html);
    }

    public function testQuoteDepth(): void
    {
        self::assertSame(0, BodyRenderer::quoteDepth('plain'));
        self::assertSame(1, BodyRenderer::quoteDepth('> one'));
        self::assertSame(2, BodyRenderer::quoteDepth('> > two'));
        self::assertSame(3, BodyRenderer::quoteDepth('>>> three'));
    }

    public function testQuoteLinesAreColouredAndCapped(): void
    {
        $html = BodyRenderer::render("> a\n>> b\n>>>>>> deep\nplain");
        self::assertStringContainsString('<span class="q1">&gt; a</span>', $html);
        self::assertStringContainsString('<span class="q2">&gt;&gt; b</span>', $html);
        self::assertStringContainsString('<span class="q4">', $html);
        self::assertStringNotContainsString('q6', $html);
        self::assertStringContainsString("\nplain", $html);
    }

    public function testLinksTrimTrailingPunctuation(): void
    {
        $html = BodyRenderer::render('See https://example.com/a?b=1&c=2. Or (https://example.com/wiki/X_(y)), done');
        self::assertStringContainsString('<a href="https://example.com/a?b=1&amp;c=2" rel="noopener noreferrer" target="_blank">https://example.com/a?b=1&amp;c=2</a>.', $html);
        self::assertStringContainsString('href="https://example.com/wiki/X_(y)"', $html);
        self::assertStringContainsString('</a>),', $html);
    }

    public function testOnlyHttpLinks(): void
    {
        $html = BodyRenderer::render('javascript:alert(1) ftp://x.example "https://a.example/"onmouseover=1');
        self::assertSame(1, substr_count($html, '<a '));
        self::assertStringNotContainsString('href="javascript', $html);
        self::assertStringNotContainsString(' onmouseover', $html);
    }

    public function testInvalidUtf8IsSubstituted(): void
    {
        self::assertStringContainsString("\u{FFFD}", BodyRenderer::render("bad \xff byte"));
    }
}
