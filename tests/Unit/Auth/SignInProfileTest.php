<?php

declare(strict_types=1);

namespace Inferno\Tests\Unit\Auth;

use Inferno\Auth\Oidc\Profile;
use Inferno\Auth\Oidc\ProviderKind;
use Inferno\Auth\Oidc\ProviderMetadata;
use Inferno\User\UsernamePolicy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** What the board makes of what a sign-in provider says about a person. */
final class SignInProfileTest extends TestCase
{
    public function testAnAddressIsOnlyVouchedForWhenItIsOne(): void
    {
        $profile = Profile::of('1', 'Mira@Example.TEST', true, []);
        self::assertSame(['mira@example.test', true], [$profile->email, $profile->emailVerified]);
        self::assertFalse(Profile::of('1', 'mira@example.test', false, [])->emailVerified);
        foreach ([null, 42, ['mira@example.test'], '', 'mira', "mira@example.test\nBcc: x@example.test", str_repeat('a', 250) . '@example.test'] as $nonsense) {
            $profile = Profile::of('1', $nonsense, true, []);
            self::assertSame(['', false], [$profile->email, $profile->emailVerified]);
        }
    }

    public function testNamesAreCleanedAndKeepTheirOrder(): void
    {
        self::assertSame(
            ['octo-mira', 'Mira K.', 'mira'],
            Profile::of('1', null, false, [null, " octo-mira\u{200B}\n", '', 7, 'Mira K.', 'octo-mira', 'mira@example.test', ['x'], '   '])->names,
        );
        self::assertSame([str_repeat('ß', 50)], Profile::of('1', null, false, [str_repeat('ß', 80)])->names);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function names(): array
    {
        return [
            'as it is' => ['Mira K-Smith', 'Mira K-Smith'],
            'other scripts' => ['Мира 美羅', 'Мира 美羅'],
            'decorations' => ['✨ Luna ✨', 'Luna'],
            'separators around it' => ['__luna__', 'luna'],
            'several separators' => ['mira.._k', 'mira.k'],
            'several in a real name' => ['Mira K.-Smith', 'Mira K.Smith'],
            'apostrophes' => ["O’Brien d'Arc", 'OBrien dArc'],
            'other signs' => ['mira|streams (live)', 'mira streams live'],
            'a full stop at the end' => ['Mira K.', 'Mira K'],
            'nothing left' => ['✨🐙✨', ''],
            'invisible signs' => ["mi\u{200B}ra", 'mira'],
        ];
    }

    #[DataProvider('names')]
    public function testNamesBecomeOnesPeopleCanHaveHere(string $name, string $expected): void
    {
        $policy = new UsernamePolicy();
        self::assertSame($expected, $policy->tidy($name));
        if ($expected !== '') {
            self::assertNotSame('auth.username_invalid_chars', $policy->validate($expected, 2, 50));
        }
    }

    public function testOnlyThePermanentNumberOfAnAccountIdentifiesSomeone(): void
    {
        foreach ([ProviderKind::GitHub, ProviderKind::Discord] as $kind) {
            self::assertTrue($kind->isSubject('5839201'));
            self::assertTrue($kind->isSubject('80351110224678912'));
            foreach (['', '0', '012', '-5', 'octocat', '5e3', "5839201\n", ' 5839201', str_repeat('9', 21)] as $other) {
                self::assertFalse($kind->isSubject($other), $other);
            }
        }
        self::assertTrue(ProviderKind::OpenId->isSubject('auth0|5f7c8ec7c33c6c004bbafe82'));
        self::assertTrue(ProviderKind::OpenId->isSubject(str_repeat('a', 255)));
        foreach (['', str_repeat('a', 256), "abc\n", 'jürgen'] as $other) {
            self::assertFalse(ProviderKind::OpenId->isSubject($other), $other);
        }
    }

    public function testAProviderSaysWhetherItNamesItselfInItsAnswers(): void
    {
        $document = [
            'issuer' => 'https://id.example.test', 'authorization_endpoint' => 'https://id.example.test/a', 'token_endpoint' => 'https://id.example.test/t',
            'jwks_uri' => 'https://id.example.test/k',
        ];
        self::assertFalse(ProviderMetadata::fromDocument($document, 'https://id.example.test')->namesItself);
        self::assertFalse(ProviderMetadata::fromDocument($document + ['authorization_response_iss_parameter_supported' => 'true'], 'https://id.example.test')->namesItself);
        self::assertTrue(ProviderMetadata::fromDocument($document + ['authorization_response_iss_parameter_supported' => true], 'https://id.example.test')->namesItself);
        self::assertTrue(ProviderKind::Discord->metadata()?->namesItself);
        self::assertFalse(ProviderKind::GitHub->metadata()?->namesItself);
        self::assertNull(ProviderKind::OpenId->metadata());
    }
}
