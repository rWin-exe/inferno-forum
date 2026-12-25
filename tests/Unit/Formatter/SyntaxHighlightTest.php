<?php

declare(strict_types=1);

namespace Inferno\Tests\Unit\Formatter;

use Inferno\Formatter\Internal\SyntaxHighlighter;
use Inferno\Tests\Support\CpuTime;
use PHPUnit\Framework\Attributes\DataProvider;

require_once __DIR__ . '/FormatterTestCase.php';

final class SyntaxHighlightTest extends FormatterTestCase
{
    /** One fence name per grammar. */
    private const array LANGUAGES = [
        'php', 'js', 'ts', 'json', 'python', 'java', 'c', 'cpp', 'cs', 'go', 'rust', 'kotlin', 'swift', 'ruby',
        'sql', 'bash', 'powershell', 'css', 'scss', 'html', 'yaml', 'toml', 'diff', 'dockerfile', 'nginx', 'lua',
    ];

    private const string MIXED = <<<'CODE'
        #!/usr/bin/env thing
        <?php // a "comment" with 'quotes' and <tags>
        /* block */ # hash <!-- markup -->
        $var = "string \" with \\ escapes"; let x = 'single' + `back${tick}`;
        function call(arg, 0x1F, 1_000, 3.14e-2, -1) { return /re[/]gex/i.test(a / b); }
        <div class="a" data-x=y>&amp; text</div><script>if (a < b) {}</script><style>.a{color:#fff}</style>
        SELECT * FROM t WHERE a = 'it''s' AND b = :id; -- trailing
        key: value
        [section]
        @@ -1 +1 @@
        -old
        +new
        r#"raw"# b'x' 'lifetime @decorator <<<EOT
        heredoc
        EOT;
        $$ dollar $$ --[[ long ]] %q{percent} &anchor ~ ${VAR} --flag -Param [string]
        ünïcödé 😀 identifiers_ä
        CODE;

    public function testHighlightsKeywordsStringsCommentsAndNumbers(): void
    {
        self::assertSame(
            '<span class="tok-k">function</span> <span class="tok-f">add</span>(<span class="tok-v">$a</span>) { '
            . '<span class="tok-k">return</span> <span class="tok-v">$a</span> + <span class="tok-n">1</span>; } '
            . '<span class="tok-c">// &lt;b&gt;</span>' . "\n"
            . '<span class="tok-v">$s</span> = <span class="tok-s">&quot;x&lt;/code&gt;&quot;</span>; '
            . '<span class="tok-k">new</span> <span class="tok-t">\DateTime</span>(); <span class="tok-l">PHP_EOL</span>; <span class="tok-l">null</span>;',
            SyntaxHighlighter::highlight("function add(\$a) { return \$a + 1; } // <b>\n\$s = \"x</code>\"; new \\DateTime(); PHP_EOL; null;", 'php'),
        );
    }

    public function testFencedBlockKeepsTheLanguageLabel(): void
    {
        self::assertSame(
            "<pre tabindex=\"0\" dir=\"ltr\"><code class=\"language-py\" data-lang=\"py\"><span class=\"tok-k\">def</span> <span class=\"tok-f\">f</span>():\n    <span class=\"tok-k\">return</span> <span class=\"tok-l\">None</span>\n</code></pre>",
            $this->html("```py\ndef f():\n    return None\n```"),
        );
    }

    public function testUnknownLanguagesAndPlainBlocksStayPlain(): void
    {
        self::assertNull(SyntaxHighlighter::highlight('return 1;', 'brainfork'));
        self::assertSame("<pre tabindex=\"0\" dir=\"ltr\"><code class=\"language-text\" data-lang=\"text\">return &lt;b&gt;\n</code></pre>", $this->html("```text\nreturn <b>\n```"));
        self::assertSame("<pre tabindex=\"0\" dir=\"ltr\"><code>return 1;\n</code></pre>", $this->html("```\nreturn 1;\n```"));
        self::assertTrue(SyntaxHighlighter::supports('tsx'));
        self::assertFalse(SyntaxHighlighter::supports('text'));
    }

    public function testRegularExpressionsAreToldApartFromDivision(): void
    {
        $html = SyntaxHighlighter::highlight("const r = /a\\/b[/]c/g; const q = x / y / z; return /^d+$/.test(s);", 'js');
        self::assertStringContainsString('<span class="tok-s">/a\/b[/]c/g</span>', (string) $html);
        self::assertStringContainsString('q = x / y / z;', (string) $html);
        self::assertStringContainsString('<span class="tok-k">return</span> <span class="tok-s">/^d+$/</span>.<span class="tok-f">test</span>', (string) $html);
    }

    public function testMemberAccessIsNotAKeyword(): void
    {
        self::assertSame(
            'obj.default = <span class="tok-v">$this</span>-&gt;list; <span class="tok-k">default</span>',
            SyntaxHighlighter::highlight('obj.default = $this->list; default', 'php'),
        );
    }

    public function testMarkupColoursTagsAttributesAndEmbeddedCode(): void
    {
        $html = (string) SyntaxHighlighter::highlight('<a href="/x" hidden>Hi &amp; bye</a><script>let a = 1;</script><style>p { margin: 0 }</style>', 'html');
        self::assertStringContainsString('<span class="tok-k">&lt;a</span> <span class="tok-a">href</span>=<span class="tok-s">&quot;/x&quot;</span> <span class="tok-a">hidden</span><span class="tok-k">&gt;</span>Hi <span class="tok-l">&amp;amp;</span> bye', $html);
        self::assertStringContainsString('<span class="tok-k">let</span> a = <span class="tok-n">1</span>;<span class="tok-k">&lt;/script</span>', $html);
        self::assertStringContainsString('<span class="tok-t">p </span>{ <span class="tok-a">margin</span>: <span class="tok-n">0</span> }', $html);
    }

    public function testShellColoursCommandsOptionsAndVariables(): void
    {
        self::assertSame(
            '<span class="tok-m">$</span> <span class="tok-f">sudo</span> <span class="tok-f">apt-get</span> install <span class="tok-a">-y</span> git '
            . '&amp;&amp; <span class="tok-f">echo</span> <span class="tok-s">&quot;$HOME&quot;</span> <span class="tok-c"># done</span>' . "\n"
            . '<span class="tok-v">NAME</span>=x <span class="tok-v">$NAME</span>',
            SyntaxHighlighter::highlight("\$ sudo apt-get install -y git && echo \"\$HOME\" # done\nNAME=x \$NAME", 'sh'),
        );
    }

    public function testDiffLines(): void
    {
        self::assertSame(
            "<span class=\"tok-m\">--- a/f</span>\n<span class=\"tok-m\">+++ b/f</span>\n<span class=\"tok-m\">@@ -1 +1 @@</span>\n<span class=\"tok-d\">-old</span>\n<span class=\"tok-i\">+new</span>\n same",
            SyntaxHighlighter::highlight("--- a/f\n+++ b/f\n@@ -1 +1 @@\n-old\n+new\n same", 'diff'),
        );
    }

    public function testUnclosedConstructsRunToTheEnd(): void
    {
        self::assertSame('<span class="tok-c">/* never closed' . "\n" . 'return 1;</span>', SyntaxHighlighter::highlight("/* never closed\nreturn 1;", 'c'));
        self::assertSame('<span class="tok-s">&quot;open</span>' . "\n" . '<span class="tok-k">return</span>', SyntaxHighlighter::highlight("\"open\nreturn", 'js'));
    }

    /**
     * Whatever the language, the highlighted markup holds exactly the code:
     * nothing is lost, duplicated or left unescaped.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function languagesAndCode(): iterable
    {
        $inputs = [
            'mixed' => self::MIXED,
            'quotes' => "\"'`\"'`",
            'unclosed' => "/* \"' <!-- <<<A\n<script>",
            'operators' => '<<= >>= ?-> :: => -> ** && || !== ... @@ $$',
        ];
        foreach (self::LANGUAGES as $language) {
            foreach ($inputs as $name => $code) {
                yield "{$language}: {$name}" => [$language, $code];
            }
        }
    }

    #[DataProvider('languagesAndCode')]
    public function testMarkupHoldsExactlyTheCode(string $language, string $code): void
    {
        $html = SyntaxHighlighter::highlight($code, $language);
        self::assertNotNull($html);
        self::assertSame($code, html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        self::assertSame(0, preg_match('/<(?!\/?span\b)|<span(?! class="tok-[a-z]">)/', $html), $html);
        $this->assertSafeHtml("<pre><code>{$html}</code></pre>", $code);
    }

    /**
     * Hostile code of the maximum length is highlighted in linear time.
     *
     * @return iterable<string, array{string}>
     */
    public static function pathologicalCode(): iterable
    {
        $size = SyntaxHighlighter::MAX_BYTES;
        yield 'unclosed comments' => [str_repeat('/*', intdiv($size, 2))];
        yield 'quotes' => [str_repeat('"\'`', intdiv($size, 3))];
        yield 'heredoc openers' => [str_repeat("<<<A\n", intdiv($size, 5))];
        yield 'words' => [str_repeat('a ', intdiv($size, 2))];
        yield 'calls far away' => [str_repeat('a' . str_repeat(' ', 40), intdiv($size, 41))];
        yield 'slashes' => [str_repeat('=/a', intdiv($size, 3))];
        yield 'tag openers' => [str_repeat('<a ', intdiv($size, 3))];
        yield 'script openers' => [str_repeat('<script>', intdiv($size, 8))];
        yield 'selector-like' => [str_repeat('a,', intdiv($size, 2))];
        yield 'colons' => [str_repeat('a:', intdiv($size, 2))];
        yield 'dollar quotes' => [str_repeat('$a$', intdiv($size, 3))];
        yield 'long brackets' => [str_repeat('--[=[', intdiv($size, 5))];
        yield 'command chain' => [str_repeat('sudo ', intdiv($size, 5))];
        yield 'one long line of keys' => [str_repeat('k', $size - 2) . ':'];
    }

    #[DataProvider('pathologicalCode')]
    public function testHostileCodeIsLinear(string $code): void
    {
        $started = CpuTime::used();
        foreach (self::LANGUAGES as $language) {
            self::assertNotNull(SyntaxHighlighter::highlight($code, $language), $language);
        }
        $elapsed = CpuTime::used() - $started;
        self::assertLessThan(3.0, $elapsed, sprintf('%.2f s for %d languages', $elapsed, count(self::LANGUAGES)));
    }

    public function testLongBlocksAndTheMessageBudgetStayPlain(): void
    {
        self::assertNull(SyntaxHighlighter::highlight(str_repeat('x', SyntaxHighlighter::MAX_BYTES + 1), 'js'));

        $block = "```js\n" . str_repeat("let a = 1;\n", intdiv(SyntaxHighlighter::MAX_BYTES - 100, 11)) . "```\n\n";
        $html = $this->html(str_repeat($block, 3));
        self::assertSame(2, substr_count($html, '<code class="language-js" data-lang="js"><span class="tok-k">let</span>'));
        self::assertSame(1, substr_count($html, '<code class="language-js" data-lang="js">let a = 1;'));
    }
}
