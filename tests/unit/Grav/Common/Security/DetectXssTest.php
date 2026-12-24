<?php

use Codeception\Util\Fixtures;
use Grav\Common\Grav;
use Grav\Common\Security;

/**
 * Class DetectXssTest
 *
 * Tests for Security::detectXss() — specifically the on_events regex hardening
 * for GHSA-9695-8fr9-hw5q (unquoted event handlers), with parallel coverage
 * for the same bypass pattern called out in GHSA-c2q3-p4jr-c55f and
 * GHSA-w8cg-7jcj-4vv2.
 *
 * Naming convention: test{Method}_{GHSA_ID}_{description}
 */
class DetectXssTest extends \PHPUnit\Framework\TestCase
{
    /** @var Grav */
    protected $grav;

    protected function setUp(): void
    {
        parent::setUp();
        $grav = Fixtures::get('grav');
        $this->grav = $grav();
    }

    // =========================================================================
    // GHSA-9695-8fr9-hw5q: unquoted on* handlers must be detected
    // =========================================================================

    /**
     * @dataProvider providerGHSA9695_UnquotedOnEvents
     */
    public function testDetectXss_GHSA9695_FlagsUnquotedEventHandler(string $payload, string $description): void
    {
        $result = Security::detectXss($payload);
        self::assertSame('on_events', $result, "Should flag on_events for: $description");
    }

    public static function providerGHSA9695_UnquotedOnEvents(): array
    {
        return [
            ['<img src=x onerror=alert(1)>', 'advisory PoC: unquoted onerror, no space before >'],
            ['<img src=x onerror=eval(atob(/Y/.source))>', 'advisory PoC: atob/regex.source obfuscation'],
            ['<svg onload=alert(1)>', 'unquoted onload on svg'],
            ['<body onload=alert(1)>', 'unquoted onload on body'],
            ['<a href=# onclick=alert(1)>x</a>', 'unquoted onclick'],
            // GHSA-c2q3-p4jr-c55f payload — the exact taxonomy escape sequence:
            ['</option></select><img src=x onerror=alert(1)>', 'GHSA-c2q3 select-context break + unquoted onerror'],
            // Obfuscation: whitespace inside the event name (e.g. on  error=)
            ['<img src=x on error=alert(1)>', 'whitespace between on and event name'],
        ];
    }

    /**
     * xmlns detection was split out of the on_events regex into its own rule so
     * the render-time output scan (Page::processTwig) can suppress it without
     * losing on*-handler coverage. Raw-input sanitization must still flag it —
     * just under the dedicated `xmlns` label now.
     *
     * @dataProvider providerXmlns
     */
    public function testDetectXss_FlagsXmlnsNamespaceDeclaration(string $payload, string $description): void
    {
        $result = Security::detectXss($payload);
        self::assertSame('xmlns', $result, "Should flag xmlns for: $description");
    }

    public static function providerXmlns(): array
    {
        return [
            ['<svg xmlns=http://example.com/ns>', 'unquoted xmlns'],
            ['<svg xmlns="http://www.w3.org/2000/svg">', 'quoted xmlns'],
        ];
    }

    /**
     * @dataProvider providerGHSA9695_QuotedOnEvents
     */
    public function testDetectXss_GHSA9695_StillFlagsQuotedEventHandlersAfterFix(string $payload, string $description): void
    {
        // Make sure tightening the regex didn't regress the previously-working
        // quoted forms.
        $result = Security::detectXss($payload);
        self::assertSame('on_events', $result, "Should still flag quoted on_events for: $description");
    }

    public static function providerGHSA9695_QuotedOnEvents(): array
    {
        return [
            ['<img src="x" onerror="alert(1)">', 'double-quoted onerror'],
            ["<img src='x' onerror='alert(1)'>", 'single-quoted onerror'],
            ['<body onload="document.location=\'evil\'">', 'quoted onload'],
            ['<svg onload="fetch(\'/x\')">', 'svg with quoted onload'],
        ];
    }

    // =========================================================================
    // GHSA-269c-h76q-8cxw: a `>` inside a quoted attribute value must not blind
    // the tag-body scan. `[^>]*?` stopped at the first literal `>` even when it
    // sat inside quotes (data to the HTML parser, not a tag boundary), so a
    // handler placed after it executed while the scan never saw it.
    // =========================================================================

    /**
     * @dataProvider providerGHSA269c_QuotedAngleBracketBypass
     */
    public function testDetectXss_GHSA269c_FlagsHandlerAfterQuotedAngleBracket(string $payload, string $description): void
    {
        $result = Security::detectXss($payload);
        self::assertSame('on_events', $result, "Should flag on_events for: $description");
    }

    public static function providerGHSA269c_QuotedAngleBracketBypass(): array
    {
        return [
            ['<img src=x title=">" onerror=alert(document.domain)>', 'advisory PoC: double-quoted > before onerror'],
            ["<img src=x title='>' onerror=alert(1)>", 'single-quoted > before onerror'],
            ['<img src=x alt="a>b>c" onmouseover=alert(1)>', 'multiple > inside quoted value'],
            ['<svg title=">" onload=alert(1)>', 'quoted > before onload on svg'],
        ];
    }

    /**
     * GHSA-269c-h76q-8cxw follow-up: a quoted attribute value butted directly
     * against the handler needs no separator, because after a quoted value the
     * HTML parser reconsumes the next char in the before-attribute-name state.
     * The first fix still required a delimiter char before `on`, so
     * `<img title="y"onerror=...>` slipped through even though it executes.
     *
     * @dataProvider providerGHSA269c_QuotedValueAdjacentToHandler
     */
    public function testDetectXss_GHSA269c_FlagsHandlerAdjacentToQuotedValue(string $payload, string $description): void
    {
        $result = Security::detectXss($payload);
        self::assertSame('on_events', $result, "Should flag on_events for: $description");
    }

    public static function providerGHSA269c_QuotedValueAdjacentToHandler(): array
    {
        return [
            ['<img title="y"onerror=alert(1)>', 'double-quoted value adjacent to onerror, no separator'],
            ["<img title='y'onerror=alert(1)>", 'single-quoted value adjacent to onerror, no separator'],
            ['<img title=""onerror=alert(1)>', 'empty double-quoted value adjacent to onerror'],
            ['<img src=x alt=">"onmouseover=alert(1)>', 'quoted > then adjacent onmouseover'],
        ];
    }

    /**
     * The xmlns rule shares the same quote-aware tag-body scan, so a quoted `>`
     * must not hide a later xmlns= declaration either.
     */
    public function testDetectXss_GHSA269c_FlagsXmlnsAfterQuotedAngleBracket(): void
    {
        $result = Security::detectXss('<svg title=">" xmlns="http://www.w3.org/2000/svg">');
        self::assertSame('xmlns', $result, 'quoted > must not blind the xmlns scan');
    }

    /**
     * xmlns adjacency mirror: a quoted value butted straight against xmlns=.
     */
    public function testDetectXss_GHSA269c_FlagsXmlnsAdjacentToQuotedValue(): void
    {
        $result = Security::detectXss('<svg title="y"xmlns="http://www.w3.org/2000/svg">');
        self::assertSame('xmlns', $result, 'quoted value adjacent to xmlns must be flagged');
    }

    /**
     * Control: a legitimate `>` inside a quoted attribute value, with no event
     * handler, must not be misread as an on_events hit.
     */
    public function testDetectXss_GHSA269c_DoesNotFlagBenignQuotedAngleBracket(): void
    {
        $result = Security::detectXss('<a title="a > b" href="/x">link</a>');
        self::assertNotSame('on_events', $result, 'benign quoted > must not trip on_events');
    }

    // =========================================================================
    // Negative coverage: legitimate content should not trip on_events
    // =========================================================================

    /**
     * @dataProvider providerSafeContent
     */
    public function testDetectXss_SafeContentReturnsNullOnEventsRule(string $payload, string $description): void
    {
        // Some safe content may still trip OTHER rules (e.g. the dangerous_tags
        // list), but the on_events rule specifically should not fire.
        $result = Security::detectXss($payload);
        self::assertNotSame('on_events', $result, "on_events must not fire for: $description");
    }

    public static function providerSafeContent(): array
    {
        return [
            ['<p>Hello world</p>', 'plain paragraph'],
            ['<a href="https://example.com">link</a>', 'link with href'],
            ['<img src="/foo.png" alt="bar">', 'plain img'],
            ['Pricing on demand', 'word starting with "on" outside any tag'],
            ['<button>Click me</button>', 'button tag (ends in "on")'],
            ['<section>content</section>', 'section tag'],
        ];
    }

    // =========================================================================
    // GHSA-w8cg-7jcj-4vv2: svg/math added to default dangerous_tags
    // =========================================================================

    /**
     * @dataProvider providerGHSAw8cg_NewlyDangerousTags
     */
    public function testDetectXss_GHSAw8cg_FlagsNewlyDangerousTags(string $payload, string $description): void
    {
        $result = Security::detectXss($payload);
        // Either dangerous_tags (new) or on_events (already covered by #1) is
        // an acceptable trip — both indicate the payload is flagged.
        self::assertNotNull($result, "Should flag: $description");
        self::assertContains(
            $result,
            ['dangerous_tags', 'on_events'],
            "Expected dangerous_tags or on_events for: $description, got '$result'"
        );
    }

    public static function providerGHSAw8cg_NewlyDangerousTags(): array
    {
        return [
            ['<svg><script>alert(1)</script></svg>', 'GHSA-w8cg svg with embedded script'],
            ['<svg></svg>', 'svg tag alone'],
            ['<math><mtext>x</mtext></math>', 'math tag (similar XML namespace risk)'],
        ];
    }

    // =========================================================================
    // GHSA-c2q3-p4jr-c55f: option/select were removed from default dangerous_tags
    // (security-config audit 2026-08-12). The tags carry no script capability;
    // the stored-XSS sink was fixed at source (grav-plugin-form select.html.twig
    // dropped its |raw filters) and the real attack payload — a context break
    // followed by an unquoted event handler — is still caught by on_events.
    // These tests lock in that split: bare option/select no longer trips the
    // heuristic, but the combined attack sequence still does.
    // =========================================================================

    /**
     * @dataProvider providerC2q3_BareOptionSelectNotFlagged
     */
    public function testDetectXss_C2q3_BareOptionSelectNotFlagged(string $payload, string $description): void
    {
        self::assertNull(
            Security::detectXss($payload),
            "Bare option/select markup should no longer be flagged: $description"
        );
    }

    public static function providerC2q3_BareOptionSelectNotFlagged(): array
    {
        return [
            ['</option></select>injected', 'option/select context break, no handler'],
            ['<select><option>x</option></select>', 'option/select wrapping'],
        ];
    }

    public function testDetectXss_C2q3_CombinedAttackStillFlagged(): void
    {
        // The exact taxonomy escape sequence from the advisory: the select-context
        // break is inert, but the unquoted onerror handler still trips on_events.
        self::assertSame(
            'on_events',
            Security::detectXss('</option></select><img src=x onerror=alert(1)>'),
            'GHSA-c2q3 real attack payload must still be flagged via on_events'
        );
    }

    // =========================================================================
    // premium#619: the invalid_protocols rule matched any word ENDING in a
    // protocol name, and the all-whitespace-stripped subject glued a
    // line-ending colon onto the next line, defeating the `\S` guard that is
    // supposed to require a URI body. A Hungarian sentence ending in
    // "mondata:" therefore read as `data:Ez...` and blocked the save.
    // =========================================================================

    /**
     * @dataProvider providerPremium619_PlainProse
     */
    public function testDetectXss_Premium619_PlainProseNotFlagged(string $content, string $description): void
    {
        self::assertNull(
            Security::detectXss($content),
            "Plain prose must not be flagged: $description"
        );
    }

    public static function providerPremium619_PlainProse(): array
    {
        return [
            ["A dokumentum egyik legismertebb mondata:\n\nEz a következő bekezdés.", 'premium#619 report: Hungarian "mondata:" at end of line'],
            ['The metadata: value is here.', 'English word ending in "data"'],
            ["metadata:\n  description: hello", 'YAML-ish key ending in "data"'],
            ['Subscribe to the feed: https://example.com/feed', 'word "feed" followed by a colon and a space'],
            ["See the data:\nbelow", 'bare "data:" at end of line, next line glued by the URL strip'],
            ["Foo bar.\ndata: baz", 'sentence break before a bare "data:"'],
            ['Errata: none. Stratadata: none.', 'two words ending in a protocol name'],
            ['Numbers (data: 2024) show a trend.', 'bare "data:" plus a space after an opening parenthesis'],
            ['Learn javascript: a practical guide', 'bare "javascript:" plus a space in running text'],
            ['user-data://flex-objects/flex.sqlite', 'Grav user-data:// stream path'],
            ['<a href="user-data://files/a.pdf">a</a>', 'user-data:// stream in an href'],
            ['<a href="x.data:foo">a</a> <a href="x-javascript:foo">b</a>', 'longer schemes that end in a protocol name'],
        ];
    }

    /**
     * The boundary fix must not cost any real detection. Every one of these is
     * a scheme sitting in a URL position, including the forms that only the
     * tab/LF/CR strip can reassemble.
     *
     * @dataProvider providerPremium619_RealProtocolPayloads
     */
    public function testDetectXss_Premium619_RealProtocolPayloadsStillFlagged(string $payload, string $description): void
    {
        self::assertSame(
            'invalid_protocols',
            Security::detectXss($payload),
            "Should still flag invalid_protocols for: $description"
        );
    }

    public static function providerPremium619_RealProtocolPayloads(): array
    {
        return [
            ['<a href="javascript:alert(1)">x</a>', 'quoted javascript: href'],
            ['<a href=javascript:alert(1)>x</a>', 'unquoted javascript: href'],
            ['<a href=" javascript:alert(1)">x</a>', 'leading space before the scheme'],
            ['<a href="JaVaScRiPt:alert(1)">x</a>', 'mixed case'],
            ['<a href="javascript&#58;alert(1)">x</a>', 'entity-encoded colon'],
            ['<a href="&#106;avascript:alert(1)">x</a>', 'entity-encoded first character'],
            ['<a href="%6a%61%76%61%73%63%72%69%70%74:alert(1)">x</a>', 'percent-encoded scheme'],
            ["<a href=\"java\nscript:alert(1)\">x</a>", 'newline inside the scheme'],
            ["<a href=\"java\tscript:alert(1)\">x</a>", 'tab inside the scheme'],
            ['<a href="java&#10;script:alert(1)">x</a>', 'entity newline inside the scheme'],
            ['<img src="data:text/html;base64,PHNjcmlwdD5hbGVydCgxKTwvc2NyaXB0Pg==">', 'data: URI in src'],
            ["<img src=\"data:\ntext/html,<b>x</b>\">", 'data: URI split by a newline after the colon'],
            ['<a href=\'vbscript:msgbox(1)\'>x</a>', 'vbscript: scheme'],
            ['url(javascript:alert(1))', 'scheme inside a CSS url()'],
            ['[link](javascript:alert(1))', 'scheme as a markdown link target'],
            ['<a href="javascript: alert(1)">x</a>', 'space after the colon in an attribute value'],
            ["<a href='vbscript: msgbox(1)'>x</a>", 'space after the colon, single-quoted vbscript'],
            ['<a href="javascript&#x3a; alert(1)">x</a>', 'hex-entity colon followed by a space'],
            ['<a href =  "  javascript: alert(1)">x</a>', 'space after the colon, whitespace on both sides of the quote'],
            ['<a href=  javascript: alert(1)>x</a>', 'space after the colon, unquoted value after whitespace'],
            ['<a href="javascript&#x3a;alert(1)">x</a> &#xff;', 'hex-entity colon with a hex reference above 0x7F elsewhere'],
            ['<a href="javascript&#x3a;alert(1)">x</a> %ff', 'hex-entity colon with a percent-encoded invalid byte elsewhere'],
            ['<a href="&#x6a;avascript:alert(1)">x</a> \\xff;', 'hex-escaped first character with a backslash-hex byte elsewhere'],
        ];
    }

    /**
     * The attribute-value protocol rule must stay linear on `=` followed by a
     * long run of whitespace with no scheme behind it.
     */
    public function testDetectXss_LongWhitespaceRunAfterEqualsIsLinear(): void
    {
        $started = microtime(true);

        self::assertNull(Security::detectXss('=' . str_repeat(' ', 100000)));
        self::assertNull(Security::detectXss('=' . str_repeat(' ', 50000) . '"' . str_repeat(' ', 50000)));
        self::assertLessThan(2.0, microtime(true) - $started);
    }

    /**
     * The tag-body scan of the on_events and xmlns rules must not depend on how
     * many ways a tag body can be read. A double-quoted and a single-quoted
     * value around the same `>` can each be the one that is stepped over, and
     * the regex that used to do the scan tried every combination: 14 such pairs
     * in front of 64 KB took seconds, a few more hit the backtrack limit and
     * were reported as a handler that is not there.
     */
    public function testDetectXss_OverlappingQuotedValuesAreScannedOnce(): void
    {
        $pair = "=\"='>\"'";
        $started = microtime(true);

        foreach ([14, 40, 4000] as $pairs) {
            $payload = '<' . str_repeat($pair, $pairs) . '=">' . str_repeat('a', 64000);
            self::assertNull(Security::detectXss($payload), "$pairs overlapping pairs, no handler");
            self::assertNull(Security::detectXss($payload, ['enabled_rules' => ['xmlns' => true]]));
        }
        self::assertLessThan(2.0, microtime(true) - $started);
    }

    /**
     * Either reading of such a pair can be the one that leads to the handler,
     * so both have to be followed.
     *
     * @dataProvider providerOverlappingQuotedValues
     */
    public function testDetectXss_OverlappingQuotedValuesStillReachTheHandler(string $payload, string $description): void
    {
        self::assertSame('on_events', Security::detectXss($payload), "Should flag: $description");
    }

    public function providerOverlappingQuotedValues(): array
    {
        return [
            'only the single-quoted value covers the second >' => ["<x =\"='>\">' onclick=alert(1)>", 'single-quoted reading'],
            'only the double-quoted value covers the second >' => ["<x ='=\">'>\" onclick=alert(1)>", 'double-quoted reading'],
            'handler after many pairs' => ['<x ' . str_repeat("=\"='>\"'", 40) . ' onerror=alert(1)>', 'any reading'],
            'handler glued to the last pair' => ['<x ' . str_repeat("=\"='>\"'", 40) . 'onerror=alert(1)>', 'closing quote as the separator'],
            'handler glued to a quoted <' => ['<img title="a<b"onerror=alert(1)>', 'scan restarts at the inner <'],
            'handler glued to a quoted > then <' => ['<img title="a>b<c"onerror=alert(1)>', 'quoted value stepped over as one unit'],
        ];
    }

    /**
     * What is left once the last reading is stuck at a bare `>` is not in a tag,
     * and neither is a quoted value that no tag leads up to.
     */
    public function testDetectXss_OverlappingQuotedValuesDoNotLeakPastTheTag(): void
    {
        self::assertNull(Security::detectXss("<x =\"='>\"> onclick=alert(1)"));
        self::assertNull(Security::detectXss("<x ='=\">'> onclick=alert(1)"));
        self::assertNull(Security::detectXss('<b>bold</b> title=">"onclick=alert(1)'));
    }

    /**
     * The handler pattern is looked for in the whole value now and only then
     * checked against the tags, so a long run of blank lines or letters behind
     * an "on" in plain text must not run it into the backtrack limit, which
     * the fail-closed check reads as a hit.
     */
    public function testDetectXss_LongRunAfterOnOutsideATagIsNotAHit(): void
    {
        self::assertNull(Security::detectXss('<p>Switch it on' . str_repeat("\n", 1100000) . 'again</p>'));
        self::assertNull(Security::detectXss('<p>Switch it on ' . str_repeat('a', 1100000) . '</p>'));
        self::assertSame('on_events', Security::detectXss('<p on' . str_repeat("\n", 1100000) . 'click=alert(1)>'));
    }
}
