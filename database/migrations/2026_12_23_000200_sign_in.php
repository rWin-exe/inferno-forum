<?php

declare(strict_types=1);

use Inferno\Database\Migration;
use Inferno\Database\Schema\Blueprint;
use Inferno\Database\Schema\Schema;

/**
 * How members prove who they are, and what limits guessing.
 */
return new class extends Migration {
    public function up(Schema $schema): void
    {
        $schema->create('sessions', static function (Blueprint $t): void {
            $t->string('id', 64)->ascii();
            $t->integer('user_id')->default(0);
            $t->text('data')->nullable();
            $t->string('ip', 45)->default('');
            $t->string('user_agent', 255)->default('');
            $t->timestamp('created_at');
            $t->timestamp('last_activity_at');
            $t->timestamp('expires_at');
            $t->primary('id');
            $t->index('user_id');
            $t->index('expires_at');
        });

        // "Stay signed in". Tokens rotate their validator in place (same selector), so a replayed old validator reveals
        // theft.
        $schema->create('remember_tokens', static function (Blueprint $t): void {
            $t->string('selector', 32)->ascii();
            $t->string('validator_hash', 64)->ascii();
            // Valid for a short while after a rotation, to tolerate parallel requests (restored tabs).
            $t->string('previous_hash', 64)->ascii()->default('');
            $t->timestamp('rotated_at')->default(0);
            $t->integer('user_id');
            $t->string('user_agent', 255)->default('');
            $t->timestamp('created_at');
            $t->timestamp('last_used_at')->default(0);
            $t->timestamp('expires_at');
            $t->primary('selector');
            $t->index('user_id');
            $t->index('expires_at');
        });

        $schema->create('user_tokens', static function (Blueprint $t): void {
            $t->string('token_hash', 64)->ascii();
            $t->integer('user_id');
            $t->string('purpose', 20);
            $t->string('payload', 255)->default('');
            $t->timestamp('created_at');
            $t->timestamp('expires_at');
            $t->primary('token_hash');
            $t->index(['user_id', 'purpose']);
        });

        $schema->create('totp_recovery_codes', static function (Blueprint $t): void {
            $t->integer('user_id');
            $t->string('code_hash', 64)->ascii();
            $t->timestamp('used_at')->default(0);
            $t->primary(['user_id', 'code_hash']);
        });

        // WebAuthn credentials.
        $schema->create('passkeys', static function (Blueprint $t): void {
            $t->id();
            $t->integer('user_id');
            // Credential ids can be up to 1023 bytes; they are found by their SHA-256.
            $t->text('credential_id');
            $t->string('credential_hash', 64)->ascii();
            $t->text('public_key');
            $t->integer('algorithm');
            $t->bigInteger('sign_count')->default(0);
            $t->string('name', 100);
            $t->string('transports', 100)->default('');
            $t->boolean('backup_eligible');
            $t->boolean('backed_up');
            $t->timestamp('created_at');
            $t->timestamp('last_used_at')->default(0);
            $t->unique('credential_hash');
            $t->index('user_id');
        });

        // Services members sign in with. Each sign-in in progress lives in the browser's session, not here.
        $schema->create('auth_providers', static function (Blueprint $t): void {
            $t->id();
            // How the board talks to the provider (see ProviderKind).
            $t->string('kind', 20)->ascii()->default('oidc');
            $t->string('name', 40);
            $t->string('issuer', 255)->ascii();
            $t->string('client_id', 300)->binary();
            // XChaCha20-Poly1305 with the 'oidc' key, base64url.
            $t->text('client_secret');
            $t->string('scopes', 255)->ascii()->default('openid email profile');
            $t->boolean('is_enabled')->default(true);
            // Whether someone without an account may create one with this provider.
            $t->boolean('allow_registration');
            $t->integer('display_order')->default(0);
            $t->timestamp('created_at');
        });

        // A person at a provider (provider and subject) belongs to one member.
        $schema->create('user_identities', static function (Blueprint $t): void {
            $t->id();
            $t->integer('provider_id');
            // The provider's identifier for the person: case-sensitive, at most 255 characters.
            $t->string('subject', 255)->ascii();
            $t->integer('user_id');
            // The address the provider gave at the last sign-in, for the member's overview.
            $t->string('email', 254)->default('');
            $t->timestamp('created_at');
            $t->timestamp('last_used_at')->default(0);
            $t->unique(['provider_id', 'subject']);
            // One account per provider and member: a second one is connected after the first is gone.
            $t->unique(['user_id', 'provider_id']);
        });

        // The browsers each account signed in with, as a keyed hash of a random token kept in a cookie.
        $schema->create('known_browsers', static function (Blueprint $t): void {
            $t->integer('user_id');
            $t->string('token_hash', 64);
            $t->string('user_agent', 255)->default('');
            $t->timestamp('created_at');
            $t->timestamp('last_used_at');
            $t->primary(['user_id', 'token_hash']);
            $t->index('last_used_at');
        });

        $schema->create('login_log', static function (Blueprint $t): void {
            $t->id();
            $t->integer('user_id')->default(0);
            $t->string('login', 100)->default('');
            $t->string('ip', 45)->default('');
            $t->string('user_agent', 255)->default('');
            $t->boolean('success');
            $t->string('reason', 30)->default('');
            $t->timestamp('created_at');
            $t->index(['user_id', 'created_at']);
            $t->index('created_at');
            $t->index(['ip', 'user_id']);
        });

        $schema->create('rate_limits', static function (Blueprint $t): void {
            $t->string('bucket', 191)->ascii();
            $t->integer('hits')->default(0);
            $t->timestamp('window_started_at');
            $t->timestamp('expires_at');
            $t->primary('bucket');
            $t->index('expires_at');
        });

        // Keys for the REST API. Each key acts as one member; only its hash is stored.
        $schema->create('api_keys', static function (Blueprint $t): void {
            $t->id();
            $t->string('name', 100);
            $t->integer('user_id');
            // The first characters, so administrators can tell keys apart.
            $t->string('key_prefix', 16);
            $t->string('key_hash', 64);
            // Separated by commas (see ApiScope).
            $t->string('scopes', 100);
            // Made by the member on their account page. Such a key works only while the member's group may create keys.
            $t->boolean('self_service');
            $t->integer('created_by')->default(0);
            $t->timestamp('created_at');
            $t->timestamp('last_used_at')->default(0);
            $t->timestamp('expires_at')->default(0);
            $t->timestamp('revoked_at')->default(0);
            $t->unique('key_hash');
            $t->index('user_id');
        });
    }
};
