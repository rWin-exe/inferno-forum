<?php

declare(strict_types=1);

namespace Inferno\Tests\Unit\View;

use Inferno\View\Engine;
use Inferno\View\SafeHtml;
use Inferno\View\TemplateCompiler;
use Inferno\View\TemplateException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TemplateCompilerTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/inferno-views-' . bin2hex(random_bytes(4));
        mkdir($this->directory . '/views/layouts', 0o777, true);
        mkdir($this->directory . '/cache');
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->directory));
    }

    /**
     * @param array<string, mixed> $data
     */
    private function render(string $template, array $data = [], array $extra = []): string
    {
        foreach (['page' => $template, ...$extra] as $name => $source) {
            file_put_contents($this->directory . '/views/' . $name . '.html', $source);
        }
        $engine = new Engine($this->directory . '/views', $this->directory . '/cache', checkFreshness: true);
        return $engine->render('page', $data);
    }

    public function testEscapesOutputByDefault(): void
    {
        self::assertSame('&lt;script&gt;alert(&quot;x&quot;)&lt;/script&gt;', $this->render('{{ $v }}', ['v' => '<script>alert("x")</script>']));
    }

    public function testSafeHtmlPassesThrough(): void
    {
        self::assertSame('<b>ok</b>', $this->render('{{ $v }}', ['v' => new SafeHtml('<b>ok</b>')]));
    }

    public function testRawEchoAndLiteralBraces(): void
    {
        self::assertSame('<i>x</i> {{ $v }}', $this->render('{!! $v !!} @{{ $v }}', ['v' => '<i>x</i>']));
    }

    public function testCommentsAreRemoved(): void
    {
        self::assertSame('ab', $this->render('a{{-- secret {{ $x }} --}}b'));
    }

    public function testControlFlowAndForelse(): void
    {
        $template = "@if (\$n > 1)many@elseif (\$n === 1)one@else none@endif|@forelse (\$items as \$i){{ \$i }},@empty empty@endforelse";
        self::assertSame('many|a,b,', $this->render($template, ['n' => 2, 'items' => ['a', 'b']]));
        self::assertSame(' none| empty', $this->render($template, ['n' => 0, 'items' => []]));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function gluedDirectives(): iterable
    {
        yield 'chained directives' => ['@if ($a)A@else@if ($b)B@endif@endif', 'B'];
        yield 'terminator glued to text' => ['<input @if ($a)autofocus@endif>', '<input >'];
        yield 'email address stays text' => ['mail me@example.com', 'mail me@example.com'];
        yield 'terminator-like domain stays text' => ['user@endif.com', 'user@endif.com'];
    }

    #[DataProvider('gluedDirectives')]
    public function testGluedDirectives(string $template, string $expected): void
    {
        self::assertSame($expected, $this->render($template, ['a' => false, 'b' => true]));
    }

    public function testArgumentsMayContainParenthesesInStrings(): void
    {
        self::assertSame('yes', $this->render("@if (str_contains(\$v, ')'))yes@endif", ['v' => 'a)b']));
    }

    public function testLayoutsSectionsAndStacks(): void
    {
        $layout = '<title>@yield(\'title\', \'Default\')</title><main>@yield(\'content\')</main>@stack(\'js\')';
        $page = "@extends('layouts/base')@section('title', \$title)@section('content')Hi {{ \$name }}@endsection@push('js')<script></script>@endpush";
        self::assertSame(
            '<title>A &amp; B</title><main>Hi &lt;Bob&gt;</main><script></script>',
            $this->render($page, ['title' => 'A & B', 'name' => '<Bob>'], ['layouts/base' => $layout]),
        );
    }

    public function testIncludesOnlyReceiveExplicitData(): void
    {
        $output = $this->render("@include('partial', ['x' => 1])", ['secret' => 's'], ['partial' => '{{ $x }}{{ isset($secret) ? "leak" : "" }}']);
        self::assertSame('1', $output);
    }

    public function testPhpOpenTagsInTextAreNeutralised(): void
    {
        self::assertSame('<?php echo 1; ?>', $this->render('<?php echo 1; ?>'));
    }

    public function testUnknownAtWordsAreLeftAlone(): void
    {
        self::assertSame('@media (x) {} @someone', $this->render('@media (x) {} @someone'));
    }

    public function testUnclosedEchoIsACompileError(): void
    {
        $this->expectException(TemplateException::class);
        new TemplateCompiler()->compile('{{ $x', 'broken');
    }

    public function testRenderFailureDoesNotLeakOutputBuffers(): void
    {
        $level = ob_get_level();
        try {
            $this->render('before {{ throw new \RuntimeException("boom") }} after');
            self::fail('Expected exception');
        } catch (\RuntimeException $e) {
            self::assertSame('boom', $e->getMessage());
        }
        self::assertSame($level, ob_get_level());
    }
}
