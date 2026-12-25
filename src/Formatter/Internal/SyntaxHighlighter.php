<?php

declare(strict_types=1);

namespace Inferno\Formatter\Internal;

/**
 * Colours the code of fenced blocks on the server, so readers get highlighted
 * code without any script and the result is stored with the rendered post.
 *
 * Each language is a small lexer: an ordered list of token rules joined into
 * one regular expression and matched left to right. The rules are written so
 * a match cannot backtrack: possessive quantifiers, bounded look-arounds, and
 * lazy scans that end at their closing delimiter or at the end of the code.
 * An unclosed comment or string therefore runs to the end instead of being
 * retried at every later position, which keeps highlighting linear.
 * Identifiers are classified afterwards with a word list and a few naming
 * conventions (PascalCase types, CONSTANTS, calls), not by the expression.
 *
 * Text is escaped exactly as in plain code blocks; the only markup added is
 * `<span class="tok-…">`. Unknown languages, oversized blocks and any
 * regular-expression failure fall back to plain, escaped code.
 *
 * @internal
 *
 * @phpstan-type Grammar array{
 *     regex: string,
 *     actions: list<string>,
 *     words: array<string, string>,
 *     caseless: bool,
 *     member: bool,
 *     calls: bool,
 *     tight: bool,
 *     callsFirst: bool,
 *     pascal: bool,
 *     constants: bool,
 *     macros: bool,
 *     dashed: bool,
 *     assign: bool,
 *     commands: string,
 *     statementChars: string,
 *     commandAfter: array<string, true>
 * }
 */
final class SyntaxHighlighter
{
    /** Longer blocks stay plain: the lexer is linear, but the markup grows. */
    public const int MAX_BYTES = 50_000;

    /** Highlighted bytes per message, across all of its code blocks. */
    public const int MESSAGE_BUDGET = 100_000;

    /** Fence names (already lower-cased by the parser) and their grammar. */
    private const array ALIASES = [
        'php' => 'php', 'php8' => 'php',
        'js' => 'javascript', 'javascript' => 'javascript', 'jsx' => 'javascript', 'mjs' => 'javascript', 'cjs' => 'javascript', 'node' => 'javascript',
        'ts' => 'typescript', 'typescript' => 'typescript', 'tsx' => 'typescript', 'mts' => 'typescript', 'cts' => 'typescript',
        'json' => 'json', 'json5' => 'json', 'jsonc' => 'json', 'geojson' => 'json', 'webmanifest' => 'json',
        'py' => 'python', 'python' => 'python', 'python3' => 'python', 'py3' => 'python',
        'java' => 'java',
        'c' => 'c', 'h' => 'c',
        'cpp' => 'cpp', 'c++' => 'cpp', 'cc' => 'cpp', 'cxx' => 'cpp', 'hpp' => 'cpp', 'hh' => 'cpp', 'hxx' => 'cpp', 'ino' => 'cpp',
        'cs' => 'csharp', 'csharp' => 'csharp', 'dotnet' => 'csharp',
        'go' => 'go', 'golang' => 'go',
        'rs' => 'rust', 'rust' => 'rust',
        'kt' => 'kotlin', 'kts' => 'kotlin', 'kotlin' => 'kotlin',
        'swift' => 'swift',
        'rb' => 'ruby', 'ruby' => 'ruby', 'rake' => 'ruby', 'gemspec' => 'ruby',
        'sql' => 'sql', 'mysql' => 'sql', 'mariadb' => 'sql', 'pgsql' => 'sql', 'postgres' => 'sql', 'postgresql' => 'sql', 'plpgsql' => 'sql',
        'sqlite' => 'sql', 'plsql' => 'sql', 'tsql' => 'sql', 'mssql' => 'sql',
        'sh' => 'bash', 'bash' => 'bash', 'shell' => 'bash', 'zsh' => 'bash', 'ksh' => 'bash', 'console' => 'bash', 'shell-session' => 'bash', 'terminal' => 'bash',
        'ps1' => 'powershell', 'psm1' => 'powershell', 'powershell' => 'powershell', 'pwsh' => 'powershell',
        'css' => 'css', 'scss' => 'scss', 'less' => 'scss',
        'html' => 'markup', 'htm' => 'markup', 'xhtml' => 'markup', 'xml' => 'markup', 'svg' => 'markup', 'xsl' => 'markup', 'xslt' => 'markup',
        'rss' => 'markup', 'atom' => 'markup', 'plist' => 'markup', 'vue' => 'markup', 'svelte' => 'markup', 'markup' => 'markup', 'mathml' => 'markup',
        'yaml' => 'yaml', 'yml' => 'yaml',
        'ini' => 'ini', 'toml' => 'ini', 'cfg' => 'ini', 'conf' => 'ini', 'properties' => 'ini', 'env' => 'ini', 'dotenv' => 'ini',
        'editorconfig' => 'ini', 'gitconfig' => 'ini',
        'diff' => 'diff', 'patch' => 'diff',
        'dockerfile' => 'dockerfile', 'docker' => 'dockerfile', 'containerfile' => 'dockerfile',
        'nginx' => 'nginx', 'apache' => 'nginx', 'apacheconf' => 'nginx', 'htaccess' => 'nginx',
        'lua' => 'lua',
    ];

    private const string LINE_COMMENT = '//[^\n]*+';
    private const string BLOCK_COMMENT = '/\*(?:[^*]++|\*(?!/))*+(?:\*/)?';
    private const string HASH_COMMENT = '#[^\n]*+';
    private const string DOUBLE = '"(?:[^"\x5c\n]++|\x5c[\s\S])*+"?';
    private const string SINGLE = '\'(?:[^\'\x5c\n]++|\x5c[\s\S])*+\'?';
    private const string DOUBLE_LINES = '"(?:[^"\x5c]++|\x5c[\s\S])*+"?';
    private const string SINGLE_LINES = '\'(?:[^\'\x5c]++|\x5c[\s\S])*+\'?';
    private const string BACKTICK = '`(?:[^`\x5c]++|\x5c[\s\S])*+`?';
    private const string TRIPLE = '"""(?:[^"\x5c]++|\x5c[\s\S]|"(?!""))*+(?:""")?';
    private const string NUMBER = '(?<![\w$.])(?:0[xX][\da-fA-F_]++|0[bB][01_]++|0[oO][0-7_]++|\d[\d_]*+(?:\.\d[\d_]*+)?(?:[eE][+-]?\d++)?|\.\d[\d_]*+(?:[eE][+-]?\d++)?)(?:[a-zA-Z]\w{0,5}+)?';
    private const string IDENTIFIER = '[\p{L}_]\w*+';

    private const string JS_KEYWORDS = 'as async await break case catch class const continue debugger default delete do else export extends finally for from function if import in instanceof let new of return static super switch this throw try typeof var void while with yield';
    private const string C_KEYWORDS = 'auto break case const continue default do else enum extern for goto if inline register restrict return sizeof static struct switch typedef union volatile while _Alignas _Alignof _Atomic _Bool _Complex _Generic _Noreturn _Static_assert _Thread_local alignas alignof static_assert thread_local typeof';
    private const string C_TYPES = 'bool char double float int long short signed unsigned void size_t ssize_t ptrdiff_t intptr_t uintptr_t int8_t int16_t int32_t int64_t uint8_t uint16_t uint32_t uint64_t wchar_t char8_t char16_t char32_t FILE';
    private const string CSS_RULES = 'css';
    private const array JS_RULES = [
        ['m', '\A#![^\n]*+'],
        ['c', self::LINE_COMMENT],
        ['c', self::BLOCK_COMMENT],
        ['s', self::BACKTICK],
        ['s', self::DOUBLE],
        ['s', self::SINGLE],
        ['#re', '/(?![*/])(?:[^/\x5c\n\[]++|\x5c[^\n]|\[(?:[^\]\x5c\n]++|\x5c[^\n])*+\]?)++/[a-z]*+'],
        ['m', '@[\p{L}_$][\w$.]*+'],
        ['n', self::NUMBER],
        ['#id', '[\p{L}_$][\w$]*+'],
    ];
    private const array C_RULES = [
        ['c', self::LINE_COMMENT],
        ['c', self::BLOCK_COMMENT],
        ['m', '(?m:^[ \t]*+)#[ \t]*+[a-z]++(?:[^\n\x5c]++|\x5c[\s\S])*+'],
        ['s', '(?:u8|[LuU])?' . self::DOUBLE],
        ['s', '(?:u8|[LuU])?' . self::SINGLE],
        ['n', self::NUMBER],
        ['#id', self::IDENTIFIER],
    ];

    /**
     * Grammar definitions: ordered rules of [action, pattern]. An action is a
     * token class (k keyword, s string, n number, l literal, t type, f
     * function, v variable, a attribute, m meta, c comment, i inserted,
     * d deleted), "#id" for an identifier to classify, "#re" for a possible
     * JavaScript regular expression, "#embed" for a script or style element,
     * or "@grammar" to lex the match with another grammar.
     */
    private const array GRAMMARS = [
        'php' => [
            'rules' => [
                ['m', '<\?(?:php\b|=)?|\?>'],
                ['c', self::BLOCK_COMMENT],
                ['c', '(?://|#(?!\[))[^\n]*+'],
                ['m', '#\['],
                ['s', '<<<[ \t]*+(["\']?)([\p{L}_]\w*+)\g{-2}[^\n]*+(?:\n[\s\S]*?(?:\n[ \t]*+\g{-1}\b|\z))?'],
                ['s', self::SINGLE_LINES],
                ['s', self::DOUBLE_LINES],
                ['v', '\$++[\p{L}_]\w*+'],
                ['n', self::NUMBER],
                ['#id', '[\p{L}_\x5c][\w\x5c]*+'],
            ],
            'keywords' => 'abstract and as break case catch class clone const continue declare default do echo else elseif empty enddeclare endfor endforeach endif endswitch endwhile enum extends final finally fn for foreach function global goto if implements include include_once instanceof insteadof interface isset list match namespace new or print private protected public readonly require require_once return static switch throw trait try unset use var while xor yield from',
            'literals' => 'true false null',
            'types' => 'array bool callable float int iterable mixed never object string void self parent',
            'caseless' => true, 'member' => true, 'calls' => true, 'pascal' => true, 'constants' => true,
        ],
        'javascript' => [
            'rules' => self::JS_RULES,
            'keywords' => self::JS_KEYWORDS,
            'literals' => 'true false null undefined NaN Infinity',
            'member' => true, 'calls' => true, 'pascal' => true, 'constants' => true,
        ],
        'typescript' => [
            'rules' => self::JS_RULES,
            'keywords' => self::JS_KEYWORDS . ' abstract declare enum implements interface keyof namespace private protected public readonly type infer is satisfies override asserts unique global module',
            'literals' => 'true false null undefined NaN Infinity',
            'types' => 'any boolean never number object string symbol unknown bigint',
            'member' => true, 'calls' => true, 'pascal' => true, 'constants' => true,
        ],
        'json' => [
            'rules' => [
                ['c', self::LINE_COMMENT],
                ['c', self::BLOCK_COMMENT],
                ['a', '"(?:[^"\x5c\n]++|\x5c[^\n])*+"(?=[ \t]*+:)'],
                ['s', self::DOUBLE],
                ['n', '(?<![\w.])-?\d++(?:\.\d++)?(?:[eE][+-]?\d++)?'],
                ['#id', self::IDENTIFIER],
            ],
            'literals' => 'true false null',
        ],
        'python' => [
            'rules' => [
                ['c', self::HASH_COMMENT],
                ['s', '(?i:[rbuf]{1,2})?(?:"""(?:[^"\x5c]++|\x5c[\s\S]|"(?!""))*+(?:""")?|\'\'\'(?:[^\'\x5c]++|\x5c[\s\S]|\'(?!\'\'))*+(?:\'\'\')?)'],
                ['s', '(?i:[rbuf]{1,2})?(?:' . self::DOUBLE . '|' . self::SINGLE . ')'],
                ['m', '(?m:^[ \t]*+)@[\p{L}_][\w.]*+'],
                ['n', self::NUMBER],
                ['#id', self::IDENTIFIER],
            ],
            'keywords' => 'and as assert async await break class continue def del elif else except finally for from global if import in is lambda nonlocal not or pass raise return try while with yield self cls',
            'literals' => 'True False None NotImplemented Ellipsis',
            'member' => true, 'calls' => true, 'pascal' => true, 'constants' => true,
        ],
        'java' => [
            'rules' => [
                ['c', self::LINE_COMMENT],
                ['c', self::BLOCK_COMMENT],
                ['s', self::TRIPLE],
                ['s', self::DOUBLE],
                ['s', self::SINGLE],
                ['m', '@(?!interface\b)[\p{L}_][\w.]*+'],
                ['n', self::NUMBER],
                ['#id', self::IDENTIFIER],
            ],
            'keywords' => 'abstract assert break case catch class continue default do else enum extends final finally for if implements import instanceof interface native new package permits private protected public record return sealed static strictfp super switch synchronized this throw throws transient try var volatile while yield',
            'literals' => 'true false null',
            'types' => 'boolean byte char double float int long short void',
            'member' => true, 'calls' => true, 'pascal' => true, 'constants' => true,
        ],
        'c' => [
            'rules' => self::C_RULES,
            'keywords' => self::C_KEYWORDS,
            'literals' => 'NULL true false nullptr',
            'types' => self::C_TYPES,
            'member' => true, 'calls' => true, 'constants' => true,
        ],
        'cpp' => [
            'rules' => self::C_RULES,
            'keywords' => self::C_KEYWORDS . ' and asm catch class concept consteval constexpr constinit co_await co_return co_yield decltype delete explicit export final friend mutable namespace new noexcept not operator or override private protected public requires static_cast dynamic_cast reinterpret_cast const_cast template this throw try typeid typename using virtual xor',
            'literals' => 'NULL true false nullptr',
            'types' => self::C_TYPES,
            'member' => true, 'calls' => true, 'pascal' => true, 'constants' => true,
        ],
        'csharp' => [
            'rules' => [
                ['c', self::LINE_COMMENT],
                ['c', self::BLOCK_COMMENT],
                ['m', '(?m:^[ \t]*+)#[ \t]*+[a-z]++[^\n]*+'],
                ['s', '\$*+"""[\s\S]*?(?:"""|\z)'],
                ['s', '(?:\$@|@\$|@)"(?:[^"]++|"")*+"?'],
                ['s', '\$?' . self::DOUBLE],
                ['s', self::SINGLE],
                ['n', self::NUMBER],
                ['#id', '@?[\p{L}_]\w*+'],
            ],
            'keywords' => 'abstract as async await base break case catch checked class const continue default delegate do else enum event explicit extern finally fixed for foreach get goto if implicit in init interface internal is lock namespace new operator out override params private protected public readonly record ref required return sealed set sizeof stackalloc static struct switch this throw try typeof unchecked unsafe using var virtual volatile when where while yield',
            'literals' => 'true false null',
            'types' => 'bool byte char decimal double dynamic float int long nint nuint object sbyte short string uint ulong ushort void',
            'member' => true, 'calls' => true, 'callsFirst' => true, 'pascal' => true,
        ],
        'go' => [
            'rules' => [
                ['c', self::LINE_COMMENT],
                ['c', self::BLOCK_COMMENT],
                ['s', self::DOUBLE],
                ['s', '`[^`]*+`?'],
                ['s', self::SINGLE],
                ['n', self::NUMBER],
                ['#id', self::IDENTIFIER],
            ],
            'keywords' => 'break case chan const continue default defer else fallthrough for func go goto if import interface map package range return select struct switch type var',
            'literals' => 'true false nil iota',
            'types' => 'any bool byte comparable complex64 complex128 error float32 float64 int int8 int16 int32 int64 rune string uint uint8 uint16 uint32 uint64 uintptr',
            'member' => true, 'calls' => true,
        ],
        'rust' => [
            'rules' => [
                ['c', self::LINE_COMMENT],
                ['c', self::BLOCK_COMMENT],
                ['m', '#!?\[[^\]\n]*+\]?'],
                ['s', 'b?r(#*+)"[\s\S]*?(?:"\g{-1}|\z)'],
                ['s', 'b?' . self::DOUBLE_LINES],
                ['s', 'b?\'(?:[^\'\x5c\n]|\x5c(?:x[\da-fA-F]{2}|u\{[\da-fA-F]{1,6}\}|[^\n]))\''],
                ['v', '\'[\p{L}_]\w*+(?!\')'],
                ['n', self::NUMBER],
                ['#id', self::IDENTIFIER],
            ],
            'keywords' => 'as async await break const continue crate dyn else enum extern fn for if impl in let loop match mod move mut pub ref return self Self static struct super trait type unsafe use where while yield',
            'literals' => 'true false',
            'types' => 'bool char f32 f64 i8 i16 i32 i64 i128 isize str u8 u16 u32 u64 u128 usize',
            'member' => true, 'calls' => true, 'macros' => true, 'pascal' => true, 'constants' => true,
        ],
        'kotlin' => [
            'rules' => [
                ['c', self::LINE_COMMENT],
                ['c', self::BLOCK_COMMENT],
                ['s', self::TRIPLE],
                ['s', self::DOUBLE],
                ['s', self::SINGLE],
                ['m', '@[\p{L}_][\w.]*+'],
                ['n', self::NUMBER],
                ['#id', self::IDENTIFIER],
            ],
            'keywords' => 'abstract actual annotation as break by catch class companion const constructor continue crossinline data do else enum expect external final finally for fun if import in infix init inline inner interface internal is lateinit noinline object open operator out override package private protected public reified return sealed super suspend tailrec this throw try typealias val var vararg when where while',
            'literals' => 'true false null',
            'member' => true, 'calls' => true, 'pascal' => true, 'constants' => true,
        ],
        'swift' => [
            'rules' => [
                ['c', self::LINE_COMMENT],
                ['c', self::BLOCK_COMMENT],
                ['s', self::TRIPLE],
                ['s', self::DOUBLE],
                ['m', '@[\p{L}_]\w*+'],
                ['m', '#(?:if|elseif|else|endif|available|unavailable|selector|keyPath|warning|error|sourceLocation|file|line|function|column)\b'],
                ['n', self::NUMBER],
                ['#id', self::IDENTIFIER],
            ],
            'keywords' => 'actor any associatedtype async await break case catch class continue default defer deinit do else enum extension fallthrough fileprivate for func guard if import in indirect infix init inout internal is lazy let mutating nonisolated open operator override postfix precedencegroup prefix private protocol public repeat required rethrows return self Self some static struct subscript super switch throw throws try typealias var weak where while',
            'literals' => 'true false nil',
            'member' => true, 'calls' => true, 'pascal' => true,
        ],
        'ruby' => [
            'rules' => [
                ['c', '(?m:^=begin\b[\s\S]*?(?:^=end\b[^\n]*+|\z))'],
                ['c', self::HASH_COMMENT],
                ['s', self::DOUBLE_LINES],
                ['s', self::SINGLE_LINES],
                ['s', self::BACKTICK],
                ['s', '%[qQwWiI](?:\{[^}]*+\}?|\([^)]*+\)?|\[[^\]]*+\]?|<[^>]*+>?|\|[^|]*+\|?)'],
                ['l', '(?<![:\w]):[\p{L}_]\w*+[?!=]?'],
                ['a', '[\p{L}_]\w*+:(?!:)'],
                ['v', '@@?[\p{L}_]\w*+|\$[\p{L}_]\w*+|\$[!@&`\'+~=/\x5c,;.<>_*$?:"\d]'],
                ['n', self::NUMBER],
                ['#id', '[\p{L}_]\w*+(?:[?!](?!=))?+'],
            ],
            'keywords' => 'BEGIN END alias and begin break case class def defined? do else elsif end ensure for if in module next not or redo rescue retry return self super then undef unless until when while yield require require_relative',
            'literals' => 'true false nil',
            'member' => true, 'calls' => true, 'pascal' => true, 'constants' => true,
        ],
        'sql' => [
            'rules' => [
                ['c', '--[^\n]*+'],
                ['c', self::BLOCK_COMMENT],
                ['c', '(?m:^[ \t]*+)#[^\n]*+'],
                ['s', '\'(?:[^\'\x5c]++|\'\'|\x5c[\s\S])*+\'?'],
                ['s', '\$([\p{L}_]\w*+|)\$[\s\S]*?(?:\$\g{-1}\$|\z)'],
                ['s', '"(?:[^"\n]++|"")*+"?'],
                ['v', '(?<![:\w@])(?::|@@?)[\p{L}_]\w*+|\$\d++|\?'],
                ['n', self::NUMBER],
                ['#id', '[\p{L}_][\w$]*+'],
            ],
            'keywords' => 'add all alter analyze and any as asc begin between by cascade case check collate column commit conflict constraint create cross current database declare default delete desc distinct do drop else end engine escape except exists explain fetch first following for foreign from full function grant group having if ilike in index inner insert intersect into is join key language lateral left like limit lock matched merge natural next nothing not nowait of offset on only or order outer over partition preceding primary procedure range recursive references rename replace restrict return returning returns revoke right rollback row rows schema select sequence set share similar skip table temp temporary then to top transaction trigger truncate unbounded union unique update upsert using vacuum values view when where window with',
            'literals' => 'null true false unknown',
            'types' => 'bigint bigserial binary bit blob bool boolean bytea char character clob date datetime decimal double enum float int integer interval json jsonb longtext mediumint mediumtext money numeric precision real serial smallint smallserial text time timestamp timestamptz tinyint tinytext uuid varbinary varchar varying xml',
            'caseless' => true, 'calls' => true, 'tight' => true,
        ],
        'bash' => [
            'rules' => [
                ['m', '\A#![^\n]*+'],
                ['m', '(?m:^[ \t]*+)\$(?=[ \t])'],
                ['c', '(?<![^\s;|&(])#[^\n]*+'],
                ['s', '\$\'(?:[^\'\x5c]++|\x5c[\s\S])*+\'?'],
                ['s', self::DOUBLE_LINES],
                ['s', '\'[^\']*+\'?'],
                ['v', '\$\{[^}\n]*+\}?|\$[\p{L}_]\w*+|\$[\d@#?$!*-]'],
                ['a', '(?<=[ \t])--?[\p{L}][\w-]*+'],
                ['n', self::NUMBER],
                ['#id', '[\p{L}_][\w-]*+'],
            ],
            'keywords' => 'if then else elif fi case esac for select while until do done in function time coproc',
            'builtins' => 'alias bg break builtin cd command continue declare echo eval exec exit export false fg getopts hash jobs kill let local printf pwd read readonly return set shift source test trap true type typeset ulimit umask unalias unset wait',
            'assign' => true, 'calls' => true,
            'commands' => 'f', 'statementChars' => "\n;|&(`{\$",
            'commandAfter' => 'then do else elif if while until sudo time exec nohup env command builtin xargs watch',
        ],
        'powershell' => [
            'rules' => [
                ['c', '<#[\s\S]*?(?:#>|\z)'],
                ['c', self::HASH_COMMENT],
                ['s', '@"\n[\s\S]*?(?:\n"@|\z)'],
                ['s', '@\'\n[\s\S]*?(?:\n\'@|\z)'],
                ['s', '"(?:[^"`]++|`[\s\S]|"")*+"?'],
                ['s', '\'(?:[^\']++|\'\')*+\'?'],
                ['v', '\$\{[^}\n]*+\}?|\$(?:[\p{L}_]\w*+(?::[\p{L}_]\w*+)?|[$?^_])'],
                ['t', '\[[\p{L}_][\w.]*+(?:\[\])?\]'],
                ['a', '(?<![\w-])-[\p{L}]\w*+'],
                ['n', self::NUMBER],
                ['#id', '[\p{L}_]\w*+(?:-[\p{L}]\w*+)*+'],
            ],
            'keywords' => 'begin break catch class continue data do dynamicparam else elseif end enum exit filter finally for foreach from function if in param process return switch throw trap try until using while',
            'caseless' => true, 'member' => true, 'calls' => true, 'dashed' => true,
        ],
        self::CSS_RULES => [
            'rules' => [
                ['c', self::BLOCK_COMMENT],
                ['s', '(?i:url)\((?:[ \t]*+(?:"[^"\n]*+"?|\'[^\'\n]*+\'?)[ \t]*+|[^)\n]*+)\)?'],
                ['@css-at', '@[\w-]++[^{};]{0,300}+'],
                ['t', '[^\s{};@/][^{};]{0,300}+(?=\{)'],
                ['v', '--[\w-]++'],
                ['a', '-?[\p{L}_][\w-]*+(?=[ \t]*+:)'],
                ['s', self::DOUBLE],
                ['s', self::SINGLE],
                ['n', '#[\da-fA-F]{3,8}\b'],
                ['k', '!(?i:important)\b'],
                ['n', self::NUMBER],
                ['#id', '-?[\p{L}_][\w-]*+'],
            ],
            'calls' => true,
        ],
        'scss' => [
            'rules' => [
                ['c', self::BLOCK_COMMENT],
                ['c', self::LINE_COMMENT],
                ['s', '(?i:url)\((?:[ \t]*+(?:"[^"\n]*+"?|\'[^\'\n]*+\'?)[ \t]*+|[^)\n]*+)\)?'],
                ['@css-at', '@[\w-]++[^{};]{0,300}+'],
                ['v', '\$[\w-]++'],
                ['t', '[^\s{};@/$][^{};]{0,300}+(?=\{)'],
                ['v', '--[\w-]++'],
                ['a', '-?[\p{L}_][\w-]*+(?=[ \t]*+:)'],
                ['s', self::DOUBLE],
                ['s', self::SINGLE],
                ['n', '#[\da-fA-F]{3,8}\b'],
                ['k', '!(?i:important|default)\b'],
                ['n', self::NUMBER],
                ['#id', '-?[\p{L}_][\w-]*+'],
            ],
            'calls' => true,
        ],
        'css-at' => [
            'rules' => [
                ['k', '\A@[\w-]++'],
                ['c', self::BLOCK_COMMENT],
                ['s', '(?i:url)\((?:[ \t]*+(?:"[^"\n]*+"?|\'[^\'\n]*+\'?)[ \t]*+|[^)\n]*+)\)?'],
                ['s', self::DOUBLE],
                ['s', self::SINGLE],
                ['v', '\$[\w-]++|--[\w-]++'],
                ['a', '-?[\p{L}_][\w-]*+(?=[ \t]*+:)'],
                ['n', self::NUMBER],
                ['#id', '-?[\p{L}_][\w-]*+'],
            ],
            'keywords' => 'and not only or',
            'calls' => true,
        ],
        'markup' => [
            'rules' => [
                ['c', '<!--(?:[^-]++|-(?!->))*+(?:-->)?'],
                ['m', '<!\[CDATA\[[\s\S]*?(?:\]\]>|\z)'],
                ['m', '<!(?i:doctype)[^>]*+>?'],
                ['@php', '<\?(?:php\b|=)[\s\S]*?(?:\?>|\z)'],
                ['m', '<\?[\s\S]*?(?:\?>|\z)'],
                ['#embed', '<((?i:script|style))\b(?:[^>"\']++|"[^"]*+"?|\'[^\']*+\'?)*+>(?:(?!</(?i:\g{-1})\b)[\s\S])*+'],
                ['@markup-tag', '</?[\p{L}_:][\w:.-]*+(?:[^<>"\']++|"[^"]*+"?|\'[^\']*+\'?)*+>?'],
                ['l', '&(?:[\p{L}\d]++|#\d++|#[xX][\da-fA-F]++);'],
            ],
        ],
        'markup-tag' => [
            'rules' => [
                ['k', '\A</?[\p{L}_:][\w:.-]*+'],
                ['k', '/?>\z'],
                ['s', '"[^"]*+"?|\'[^\']*+\'?'],
                ['s', '(?<==)[^\s"\'>]++'],
                ['a', '[^\s"\'>/=]++'],
            ],
        ],
        'yaml' => [
            'rules' => [
                ['c', '(?<!\S)#[^\n]*+'],
                ['m', '(?m:^(?:---|\.\.\.)(?=[ \t]|$))'],
                ['a', '(?m:^[ \t]*+(?:-[ \t]++)*+\K(?:"(?:[^"\x5c\n]++|\x5c.)*+"|\'(?:[^\'\n]++|\'\')*+\')(?=[ \t]*+:(?:[ \t]|$)))'],
                ['a', '(?m:^[ \t]*+(?:-[ \t]++)*+\K[^\s#\'"{}\[\],&*!|>%@`-][^\n:#]{0,200}+(?=:(?:[ \t]|$)))'],
                ['v', '(?<!\S)[&*][\w-]++'],
                ['m', '(?<!\S)!!?[\w-]*+'],
                ['s', self::DOUBLE],
                ['s', '\'(?:[^\']++|\'\')*+\'?'],
                ['l', '(?<!\S)~(?!\S)'],
                ['n', self::NUMBER],
                ['#id', self::IDENTIFIER],
            ],
            'literals' => 'true false yes no on off null',
            'caseless' => true,
        ],
        'ini' => [
            'rules' => [
                ['c', '(?m:^[ \t]*+)[;#][^\n]*+'],
                ['k', '(?m:^[ \t]*+)\[\[?[^\]\n]*+\]?\]?'],
                ['a', '(?m:^[ \t]*+(?:export[ \t]++)?)\K[^\s=:#;\[\]"\'][^=:\n]{0,200}+(?=[=:])'],
                ['s', self::TRIPLE],
                ['s', '\'\'\'[\s\S]*?(?:\'\'\'|\z)'],
                ['s', self::DOUBLE],
                ['s', '\'[^\'\n]*+\'?'],
                ['v', '\$\{[^}\n]*+\}?|%\([\w.-]++\)[sd]?|%[\w.-]++%'],
                ['n', self::NUMBER],
                ['#id', '[\p{L}_][\w-]*+'],
            ],
            'literals' => 'true false on off yes no none null',
            'caseless' => true,
        ],
        'diff' => [
            'rules' => [
                ['m', '(?m:^)(?:diff|index|similarity|rename|new file|deleted file|old mode|new mode)\b[^\n]*+'],
                ['m', '(?m:^)(?:---|\+\+\+)[ \t][^\n]*+'],
                ['m', '(?m:^)@@[^\n]*+'],
                ['i', '(?m:^)[+>][^\n]*+'],
                ['d', '(?m:^)[-<][^\n]*+'],
                ['c', '(?m:^)\x5c[^\n]*+'],
            ],
        ],
        'dockerfile' => [
            'rules' => [
                ['c', '(?m:^[ \t]*+)#[^\n]*+'],
                ['k', '(?m:^[ \t]*+)(?i:from|run|cmd|label|maintainer|expose|env|add|copy|entrypoint|volume|user|workdir|arg|onbuild|stopsignal|healthcheck|shell)\b'],
                ['s', self::DOUBLE],
                ['s', self::SINGLE],
                ['v', '\$\{[^}\n]*+\}?|\$[\p{L}_]\w*+'],
                ['a', '(?<=[ \t])--[\w-]++'],
                ['n', self::NUMBER],
                ['#id', '[\p{L}_][\w-]*+'],
            ],
            'keywords' => 'AS',
        ],
        'nginx' => [
            'rules' => [
                ['c', '(?<![^\s;{}])#[^\n]*+'],
                ['s', self::DOUBLE],
                ['s', self::SINGLE],
                ['v', '\$\{[^}\n]*+\}?|\$\w++|%\{[\w:]++\}'],
                ['m', '</?[\p{L}]\w*+[^>\n]*+>?'],
                ['n', self::NUMBER],
                ['#id', '[\p{L}_][\w.-]*+'],
            ],
            'literals' => 'on off',
            'commands' => 'k', 'statementChars' => "\n;{}",
        ],
        'lua' => [
            'rules' => [
                ['c', '--\[(=*+)\[[\s\S]*?(?:\]\g{-1}\]|\z)'],
                ['c', '--[^\n]*+'],
                ['s', '\[(=*+)\[[\s\S]*?(?:\]\g{-1}\]|\z)'],
                ['s', self::DOUBLE],
                ['s', self::SINGLE],
                ['n', self::NUMBER],
                ['#id', self::IDENTIFIER],
            ],
            'keywords' => 'and break do else elseif end for function goto if in local not or repeat return then until while',
            'literals' => 'true false nil',
            'member' => true, 'calls' => true,
        ],
    ];

    /** Splits a script or style element into its start tag and its content. */
    private const string START_TAG = '~\A<\w++(?:[^>"\']++|"[^"]*+"?|\'[^\']*+\'?)*+>~u';

    /** @var array<string, Grammar> */
    private static array $compiled = [];

    /**
     * The grammars there are, each once, in the order of their fence names.
     *
     * @return list<string>
     */
    public static function grammars(): array
    {
        return array_values(array_unique(self::ALIASES));
    }

    /** Whether a fence name has a grammar. */
    public static function supports(string $lang): bool
    {
        return isset(self::ALIASES[$lang]);
    }

    /**
     * The highlighted, escaped HTML for the code, or null to render it plain
     * (unknown language, too long, or a regular-expression failure).
     */
    public static function highlight(string $code, string $lang): ?string
    {
        $grammar = self::ALIASES[$lang] ?? null;
        if ($grammar === null || $code === '' || strlen($code) > self::MAX_BYTES) {
            return null;
        }
        return self::lex($code, $grammar);
    }

    private static function lex(string $code, string $name): ?string
    {
        $grammar = self::$compiled[$name] ??= self::compile($name);
        $html = '';
        $offset = 0;
        $length = strlen($code);
        while ($offset < $length) {
            $found = preg_match($grammar['regex'], $code, $match, PREG_OFFSET_CAPTURE, $offset);
            if ($found === false) {
                return null;
            }
            if ($found === 0) {
                break;
            }
            [$text, $start] = $match[0];
            if ($start > $offset) {
                $html .= HtmlRenderer::escape(substr($code, $offset, $start - $offset));
            }
            $offset = $start + strlen($text);
            $action = $grammar['actions'][(int) ($match['MARK'] ?? 0)];
            switch ($action) {
                case '#id':
                    $html .= self::span(self::word($grammar, $code, $start, $text), $text);
                    break;
                case '#re':
                    if (self::regexAllowed($code, $start)) {
                        $html .= self::span('s', $text);
                    } else {
                        $html .= '/';
                        $offset = $start + 1;
                    }
                    break;
                case '#embed':
                    $embedded = self::embedded($text);
                    if ($embedded === null) {
                        return null;
                    }
                    $html .= $embedded;
                    break;
                default:
                    if ($action[0] === '@') {
                        $nested = self::lex($text, substr($action, 1));
                        if ($nested === null) {
                            return null;
                        }
                        $html .= $nested;
                    } else {
                        $html .= self::span($action, $text);
                    }
            }
        }
        if ($offset < $length) {
            $html .= HtmlRenderer::escape(substr($code, $offset));
        }
        return $html;
    }

    private static function span(string $class, string $text): string
    {
        $escaped = HtmlRenderer::escape($text);
        return $class === '' || $text === '' ? $escaped : '<span class="tok-' . $class . '">' . $escaped . '</span>';
    }

    /**
     * Classifies an identifier: a listed word, then naming conventions.
     *
     * @param Grammar $grammar
     */
    private static function word(array $grammar, string $code, int $start, string $word): string
    {
        $end = $start + strlen($word);
        $member = $grammar['member'] && $start > 0
            && ($code[$start - 1] === '.' || ($start > 1 && $code[$start - 1] === '>' && $code[$start - 2] === '-'));
        if (!$member) {
            $listed = $grammar['words'][$grammar['caseless'] ? strtolower($word) : $word] ?? '';
            if ($listed !== '') {
                return $listed;
            }
        }
        $next = $code[$end] ?? '';
        if ($grammar['assign'] && $next === '=' && ($code[$end + 1] ?? '') !== '=') {
            return 'v';
        }
        $separator = strrpos($word, '\\');
        $last = $separator === false ? $word : substr($word, $separator + 1);
        $capital = $last !== '' && ctype_upper($last[0]);
        $pascal = $capital && $grammar['pascal'] && strpbrk($last, 'abcdefghijklmnopqrstuvwxyz') !== false;
        if ($pascal && !$grammar['callsFirst']) {
            return 't';
        }
        if ($grammar['calls'] && ($grammar['tight'] ? $next === '(' : self::callFollows($code, $end))) {
            return 'f';
        }
        if ($grammar['macros'] && $next === '!' && ($code[$end + 1] ?? '') !== '=') {
            return 'f';
        }
        if ($grammar['dashed'] && str_contains($word, '-')) {
            return 'f';
        }
        if ($grammar['commands'] !== '' && self::atStatementStart($grammar, $code, $start)) {
            return $grammar['commands'];
        }
        if ($pascal) {
            return 't';
        }
        if ($capital && $grammar['constants'] && strlen($last) > 1
            && strspn($last, 'ABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789_') === strlen($last)) {
            return 'l';
        }
        return '';
    }

    private static function callFollows(string $code, int $end): bool
    {
        $length = strlen($code);
        while ($end < $length && ($code[$end] === ' ' || $code[$end] === "\t")) {
            $end++;
        }
        return $end < $length && $code[$end] === '(';
    }

    /**
     * Whether a word starts a command or directive: at the start of a line or
     * after a separator, or after a word that runs another command ("sudo").
     *
     * @param Grammar $grammar
     */
    private static function atStatementStart(array $grammar, string $code, int $start): bool
    {
        $i = $start - 1;
        while ($i >= 0 && ($code[$i] === ' ' || $code[$i] === "\t")) {
            $i--;
        }
        if ($i < 0 || str_contains($grammar['statementChars'], $code[$i])) {
            return true;
        }
        $end = $i + 1;
        while ($i >= 0 && (ctype_alnum($code[$i]) || $code[$i] === '_' || $code[$i] === '-')) {
            $i--;
        }
        return $end > $i + 1 && isset($grammar['commandAfter'][substr($code, $i + 1, $end - $i - 1)]);
    }

    /**
     * A slash starts a regular expression where a value is expected: after an
     * operator, an opening bracket, a separator or a keyword like "return",
     * and not after a value, where it divides.
     */
    private static function regexAllowed(string $code, int $start): bool
    {
        $i = $start - 1;
        while ($i >= 0 && ctype_space($code[$i])) {
            $i--;
        }
        if ($i < 0 || str_contains('(,=:[!&|?{};+-*%<>~^', $code[$i])) {
            return true;
        }
        $end = $i + 1;
        while ($i >= 0 && (ctype_alnum($code[$i]) || $code[$i] === '_' || $code[$i] === '$')) {
            $i--;
        }
        return in_array(substr($code, $i + 1, $end - $i - 1), ['return', 'typeof', 'case', 'do', 'else', 'in', 'of', 'new', 'delete', 'void', 'throw', 'yield', 'await', 'instanceof'], true);
    }

    /** A script or style element: the start tag as markup, the content in its own language. */
    private static function embedded(string $element): ?string
    {
        if (preg_match(self::START_TAG, $element, $match) !== 1) {
            return self::lex($element, 'markup-tag');
        }
        $tag = $match[0];
        $content = substr($element, strlen($tag));
        $language = match (true) {
            stripos($tag, '<style') === 0 => preg_match('/\blang\s*=\s*["\']?(?:scss|sass|less)\b/i', $tag) === 1 ? 'scss' : self::CSS_RULES,
            preg_match('/\btype\s*=\s*["\']?[^"\'\s>]*json/i', $tag) === 1 => 'json',
            preg_match('/\blang\s*=\s*["\']?(?:ts|typescript)\b/i', $tag) === 1 => 'typescript',
            default => 'javascript',
        };
        $start = self::lex($tag, 'markup-tag');
        $body = $content === '' ? '' : self::lex($content, $language);
        return $start === null || $body === null ? null : $start . $body;
    }

    /** @return Grammar */
    private static function compile(string $name): array
    {
        $definition = self::GRAMMARS[$name];
        $text = static fn (string $key): string => is_string($definition[$key] ?? null) ? $definition[$key] : '';
        $flag = static fn (string $key): bool => ($definition[$key] ?? false) === true;

        $alternatives = [];
        $actions = [];
        foreach (is_array($definition['rules'] ?? null) ? $definition['rules'] : [] as $index => [$action, $pattern]) {
            $alternatives[] = '(?:' . str_replace('~', '\~', $pattern) . ')(*MARK:' . $index . ')';
            $actions[] = $action;
        }

        $words = [];
        $caseless = $flag('caseless');
        foreach (['k' => 'keywords', 'l' => 'literals', 't' => 'types', 'f' => 'builtins'] as $class => $list) {
            foreach (explode(' ', $text($list)) as $word) {
                if ($word !== '') {
                    $words[$caseless ? strtolower($word) : $word] ??= $class;
                }
            }
        }

        $commandAfter = [];
        foreach (explode(' ', $text('commandAfter')) as $word) {
            if ($word !== '') {
                $commandAfter[$word] = true;
            }
        }

        return [
            'regex' => '~' . implode('|', $alternatives) . '~u',
            'actions' => $actions,
            'words' => $words,
            'caseless' => $caseless,
            'member' => $flag('member'),
            'calls' => $flag('calls'),
            'tight' => $flag('tight'),
            'callsFirst' => $flag('callsFirst'),
            'pascal' => $flag('pascal'),
            'constants' => $flag('constants'),
            'macros' => $flag('macros'),
            'dashed' => $flag('dashed'),
            'assign' => $flag('assign'),
            'commands' => $text('commands'),
            'statementChars' => $text('statementChars'),
            'commandAfter' => $commandAfter,
        ];
    }
}
