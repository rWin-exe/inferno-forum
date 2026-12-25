<?php

declare(strict_types=1);

namespace Inferno\Http\Controller;

use Inferno\Admin\AdminLog;
use Inferno\Admin\Changes;
use Inferno\Auth\Visitor;
use Inferno\Database\Connection;
use Inferno\Http\Controller;
use Inferno\Http\Exception\ValidationException;
use Inferno\Http\Middleware\RequireAdmin;
use Inferno\Http\Request;
use Inferno\Kernel\Clock;
use Inferno\Http\Response;
use Inferno\Notice\Notice;
use Inferno\Notice\NoticeAudience;
use Inferno\Notice\NoticeService;
use Inferno\Notice\NoticeStyle;
use Inferno\Permission\Permission;
use Inferno\Routing\Attribute\Get;
use Inferno\Routing\Attribute\Post;
use Inferno\Support\LocalTime;
use Inferno\Support\Value;
use Inferno\Validation\Field;
use Inferno\View\Runtime;

/**
 * Board notices: managed under Admin → Notices, dismissed by visitors.
 */
final class NoticeController extends Controller
{
    public function __construct(
        private readonly NoticeService $notices,
        private readonly AdminLog $log,
        private readonly Connection $db,
        private readonly Clock $clock,
    ) {
    }

    #[Post('/notices/{id:int}/dismiss', name: 'notice.dismiss')]
    public function dismiss(Request $request, Visitor $visitor, int $id): Response
    {
        $notice = $this->notices->find($id) ?? $this->notFound();
        $this->notices->dismiss($visitor, $visitor->session, $notice);
        return $request->wantsJson() ? $this->json(['dismissed' => true]) : $this->safeRedirect($this->sameSiteReferer($request), $this->url('home'));
    }

    #[Get('/admin/notices', name: 'admin.notices', middleware: [RequireAdmin::class])]
    public function index(Visitor $visitor): Response
    {
        $visitor->authorize(Permission::AdminSettings);
        return $this->render('admin/notices/index', ['section' => 'notices', 'notices' => $this->notices->all(), 'now' => $this->clock->timestamp()]);
    }

    #[Get('/admin/notices/create', name: 'admin.notices.create', middleware: [RequireAdmin::class])]
    public function createForm(Visitor $visitor): Response
    {
        $visitor->authorize(Permission::AdminSettings);
        return $this->form(null);
    }

    #[Post('/admin/notices/create', middleware: [RequireAdmin::class])]
    public function create(Request $request, Visitor $visitor): Response
    {
        $visitor->authorize(Permission::AdminSettings);
        $id = $this->save($request, null);
        $this->log->record($visitor, 'notice_create', 'notice', $id, label: $this->logLabel($this->logState($id)));
        $this->flash($this->t('admin.notice_saved'));
        return $this->redirectTo('admin.notices');
    }

    #[Get('/admin/notices/{id:int}/edit', name: 'admin.notices.edit', middleware: [RequireAdmin::class])]
    public function editForm(Visitor $visitor, int $id): Response
    {
        $visitor->authorize(Permission::AdminSettings);
        return $this->form($this->notices->find($id) ?? $this->notFound());
    }

    #[Post('/admin/notices/{id:int}/edit', middleware: [RequireAdmin::class])]
    public function update(Request $request, Visitor $visitor, int $id): Response
    {
        $visitor->authorize(Permission::AdminSettings);
        $notice = $this->notices->find($id) ?? $this->notFound();
        $before = $this->logState($notice->id);
        $this->save($request, $notice->id);
        if ($request->bool('show_again')) {
            $this->notices->resetDismissals($notice->id);
        }
        $after = $this->logState($notice->id);
        $this->log->record($visitor, 'notice_update', 'notice', $notice->id, $request->bool('show_again') ? ['shown_again' => true] : [], Changes::between($before, $after), $this->logLabel($after));
        $this->flash($this->t('admin.notice_saved'));
        return $this->redirectTo('admin.notices');
    }

    #[Post('/admin/notices/{id:int}/delete', name: 'admin.notices.delete', middleware: [RequireAdmin::class])]
    public function delete(Visitor $visitor, int $id): Response
    {
        $visitor->authorize(Permission::AdminSettings);
        $notice = $this->notices->find($id) ?? $this->notFound();
        $label = $this->logLabel($this->logState($notice->id));
        $this->notices->delete($notice->id);
        $this->log->record($visitor, 'notice_delete', 'notice', $notice->id, label: $label);
        $this->flash($this->t('admin.notice_deleted'));
        return $this->redirectTo('admin.notices');
    }

    private function form(?Notice $notice): Response
    {
        return $this->render('admin/notices/form', [
            'section' => 'notices',
            'notice' => $notice,
            'styles' => NoticeStyle::cases(),
            'groups' => $this->db->pairs('SELECT id, title FROM user_groups WHERE id <> 1 ORDER BY display_priority DESC, title'),
            'startsAt' => $notice !== null && $notice->startsAt > 0 ? LocalTime::field($notice->startsAt) : '',
            'endsAt' => $notice !== null && $notice->endsAt > 0 ? LocalTime::field($notice->endsAt) : '',
            'timezone' => Runtime::timezone()->getName(),
        ]);
    }

    private function save(Request $request, ?int $id): int
    {
        $input = $this->validate($request, [
            'title' => Field::text()->max(150),
            'message' => Field::textarea()->required()->max(5000),
            'style' => Field::choice(array_column(NoticeStyle::cases(), 'value'))->required(),
            'audience' => Field::choice(array_column(NoticeAudience::cases(), 'value'))->required(),
            'group_ids' => Field::intList(),
            'dismissible' => Field::bool(),
            'active' => Field::bool(),
            'start_page_only' => Field::bool(),
            'display_order' => Field::int()->min(0)->max(1_000_000)->default(0),
            'max_messages' => Field::int()->min(0)->max(1_000_000)->default(0),
            'starts_at' => Field::text()->max(25),
            'ends_at' => Field::text()->max(25),
        ]);
        [$startsAt, $endsAt] = $this->times($input->string('starts_at'), $input->string('ends_at'));
        return $this->notices->save(
            $id,
            $input->string('title'),
            $input->string('message'),
            NoticeStyle::from($input->string('style')),
            NoticeAudience::from($input->string('audience')),
            $input->ints('group_ids'),
            $input->bool('dismissible'),
            $input->bool('active'),
            $input->int('display_order'),
            $input->int('max_messages'),
            $startsAt,
            $endsAt,
            $input->bool('start_page_only'),
        );
    }

    /**
     * The times a notice is shown from and until, as the admin entered them
     * in their own time zone; 0 where a field is empty.
     *
     * @return array{int, int}
     * @throws ValidationException
     */
    private function times(string $from, string $until): array
    {
        $errors = [];
        $times = [];
        foreach (['starts_at' => $from, 'ends_at' => $until] as $field => $value) {
            $times[$field] = trim($value) === '' ? 0 : LocalTime::parse($value);
            if ($times[$field] === null) {
                $errors[$field] = $this->t('admin.notice_time_invalid');
            }
        }
        if ($errors === [] && $times['starts_at'] > 0 && $times['ends_at'] > 0 && $times['ends_at'] <= $times['starts_at']) {
            $errors['ends_at'] = $this->t('admin.notice_ends_before_start');
        }
        if ($errors !== []) {
            throw new ValidationException($errors);
        }
        return [(int) $times['starts_at'], (int) $times['ends_at']];
    }

    /** The page the dismiss form was sent from, if it is on this board. */
    private function sameSiteReferer(Request $request): ?string
    {
        $referer = \Uri\Rfc3986\Uri::parse((string) $request->header('referer'));
        if ($referer === null || $referer->getHost() !== $request->uri->getHost() || $referer->getPort() !== $request->uri->getPort()) {
            return null;
        }
        $query = $referer->getQuery();
        return ($referer->getPath() ?: '/') . ($query !== null && $query !== '' ? '?' . $query : '');
    }

    /**
     * The notice as the admin log compares it, with its groups by title.
     *
     * @return array<string, scalar|list<string>|null>
     */
    private function logState(int $id): array
    {
        $state = $this->log->snapshot('notices', $id);
        $ids = array_filter(array_map(intval(...), explode(',', (string) ($state['group_ids'] ?? ''))));
        $state['groups'] = $ids === [] ? [] : array_map(strval(...), $this->db->column('SELECT title FROM user_groups WHERE id IN (?) ORDER BY title', [$ids]));
        unset($state['group_ids']);
        // Times are not part of the snapshot; they are logged as the board's clock has them.
        $notice = $this->notices->find($id);
        $state['shown_from'] = $notice !== null && $notice->startsAt > 0 ? gmdate('Y-m-d H:i', $notice->startsAt) . ' UTC' : '';
        $state['shown_until'] = $notice !== null && $notice->endsAt > 0 ? gmdate('Y-m-d H:i', $notice->endsAt) . ' UTC' : '';
        return $state;
    }

    /** @param array<string, scalar|list<string>|null> $state */
    private function logLabel(array $state): string
    {
        $title = Value::string($state['title'] ?? null);
        return $title !== '' ? $title : mb_substr(preg_replace('/\s+/', ' ', Value::string($state['message'] ?? null)) ?? '', 0, 80);
    }
}
