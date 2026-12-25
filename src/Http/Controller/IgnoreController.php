<?php

declare(strict_types=1);

namespace Inferno\Http\Controller;

use Inferno\Auth\Visitor;
use Inferno\Http\Controller;
use Inferno\Http\Exception\ValidationException;
use Inferno\Http\Middleware\RequireMember;
use Inferno\Http\Request;
use Inferno\Http\Response;
use Inferno\Routing\Attribute\Get;
use Inferno\Routing\Attribute\Post;
use Inferno\Support\Str;
use Inferno\User\IgnoreService;
use Inferno\User\UserRepository;

/**
 * Ignoring members, from their profile or from the account's ignore list.
 */
final class IgnoreController extends Controller
{
    public function __construct(
        private readonly IgnoreService $ignores,
        private readonly UserRepository $users,
    ) {
    }

    #[Post('/members/{id:int}/ignore', name: 'member.ignore', middleware: [RequireMember::class])]
    public function toggle(Visitor $visitor, int $id): Response
    {
        $user = $visitor->requireMember();
        $target = $this->users->find($id) ?? $this->notFound();
        if ($this->ignores->isIgnoring($user->id, $target->id)) {
            $this->ignores->unignore($user->id, $target->id);
            $this->flash($this->t('ignore.removed', ['name' => $target->username]));
        } else {
            try {
                $this->ignores->ignore($user, $target);
                $this->flash($this->t('ignore.added', ['name' => $target->username]));
            } catch (ValidationException $e) {
                $this->flash((string) array_first($e->errors), 'error');
            }
        }
        return $this->redirectTo('member', ['id' => $target->id, 'slug' => Str::slug($target->username)]);
    }

    #[Get('/account/ignored', name: 'account.ignored', middleware: [RequireMember::class])]
    public function index(Visitor $visitor): Response
    {
        $user = $visitor->requireMember();
        $members = $this->users->summaries($this->ignores->ignoredIds($user->id));
        uasort($members, static fn ($a, $b): int => strcasecmp($a->username, $b->username));
        return $this->render('account/ignored', ['user' => $user, 'section' => 'ignored', 'members' => array_values($members)]);
    }

    #[Post('/account/ignored', middleware: [RequireMember::class])]
    public function add(Request $request, Visitor $visitor): Response
    {
        $user = $visitor->requireMember();
        $name = mb_trim($request->string('username'));
        $target = $name === '' ? null : $this->users->findByUsername($name);
        if ($target === null) {
            throw new ValidationException(['username' => $this->t('ignore.error_unknown', ['name' => $name])]);
        }
        $this->ignores->ignore($user, $target);
        $this->flash($this->t('ignore.added', ['name' => $target->username]));
        return $this->redirectTo('account.ignored');
    }

    #[Post('/account/ignored/{id:int}/remove', name: 'account.ignored.remove', middleware: [RequireMember::class])]
    public function remove(Visitor $visitor, int $id): Response
    {
        $this->ignores->unignore($visitor->id, $id);
        $this->flash($this->t('ignore.removed', ['name' => $this->users->find($id)->username ?? '']));
        return $this->redirectTo('account.ignored');
    }
}
