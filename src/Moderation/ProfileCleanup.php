<?php

declare(strict_types=1);

namespace Inferno\Moderation;

use Inferno\Alert\AlertService;
use Inferno\Alert\AlertType;
use Inferno\Auth\Visitor;
use Inferno\Http\Exception\ForbiddenException;
use Inferno\I18n\ContentTranslations;
use Inferno\I18n\Translatable;
use Inferno\Permission\Permission;
use Inferno\Profile\ProfileFieldService;
use Inferno\User\AvatarService;
use Inferno\User\User;
use Inferno\User\UserRepository;
use Inferno\View\Runtime;

/**
 * Moderators removing what does not belong in a member's profile: the
 * avatar, the signature, the text about them, the custom title, the location,
 * the website or what they entered in a custom profile field. The member is
 * told what went; the moderator log keeps who removed it. A team member's
 * profile is for administrators to tidy up.
 */
final readonly class ProfileCleanup
{
    /** The parts every profile has; a custom profile field is field_<id>. @var list<string> */
    public const array PARTS = ['avatar', 'signature', 'about', 'custom_title', 'location', 'website'];

    public function __construct(
        private UserRepository $users,
        private AvatarService $avatars,
        private ProfileFieldService $fields,
        private ModerationLog $log,
        private AlertService $alerts,
        private ContentTranslations $translations,
    ) {
    }

    /** Why the visitor may not tidy up this member's profile, or null when they may. */
    public function refusal(Visitor $visitor, User $member): ?string
    {
        if (!$visitor->can(Permission::ModEditProfiles)) {
            return Runtime::translator()->get('errors.no_permission');
        }
        if ($member->isStaff && $member->id !== $visitor->id && !$visitor->can(Permission::AdminMembers)) {
            return Runtime::translator()->get('members.profile_cleanup_staff');
        }
        return null;
    }

    /**
     * The parts of the profile that have something in them: those of PARTS, in
     * that order, then the custom profile fields as field_<id>.
     *
     * @return list<string>
     */
    public function filled(User $member): array
    {
        $parts = array_keys(array_filter([
            'avatar' => $member->avatarVersion > 0,
            'signature' => $member->signature !== '',
            'about' => $member->about !== '',
            'custom_title' => $member->customTitle !== '',
            'location' => $member->location !== '',
            'website' => $member->website !== '',
        ]));
        $values = $this->fields->valuesOf($member->id);
        foreach ($this->fields->all() as $field) {
            if (($values[$field->id] ?? '') !== '') {
                $parts[] = 'field_' . $field->id;
            }
        }
        return $parts;
    }

    /** Whether this names a part of a profile, filled or not. */
    public static function isPart(string $part): bool
    {
        return in_array($part, self::PARTS, true) || preg_match('/^field_[1-9][0-9]{0,9}$/', $part) === 1;
    }

    /** The part as people call it: "Signature", or the title of a custom profile field. */
    public function label(string $part): string
    {
        $translator = Runtime::translator();
        if (str_starts_with($part, 'field_')) {
            return $this->fields->find((int) substr($part, 6))->title ?? $translator->get('members.profile_part_field');
        }
        return $translator->get('members.profile_part_' . $part);
    }

    /**
     * Removes one part of the profile; false when there was nothing to remove.
     *
     * @throws ForbiddenException when the visitor may not tidy up this profile
     */
    public function remove(Visitor $visitor, User $member, string $part): bool
    {
        $refusal = $this->refusal($visitor, $member);
        if ($refusal !== null) {
            throw new ForbiddenException($refusal);
        }
        if (!in_array($part, $this->filled($member), true)) {
            return false;
        }
        if (str_starts_with($part, 'field_')) {
            $field = $this->fields->find((int) substr($part, 6));
            if ($field === null || !$this->fields->clear($member->id, $field->id)) {
                return false;
            }
            $title = $this->translations->stored(Translatable::ProfileField, $field->id, 'title', $field->title);
            $details = ['profile_field' => $title];
            $alert = ['part' => 'field', 'field' => $title, 'field_id' => $field->id];
        } else {
            match ($part) {
                'avatar' => $this->avatars->delete($member),
                'signature' => $this->users->update($member->id, ['signature' => '', 'signature_html' => '']),
                default => $this->users->update($member->id, [$part => '']),
            };
            $details = ['part' => $part];
            $alert = ['part' => $part];
        }
        $this->log->record($visitor, 'member_profile_cleanup', 'user', $member->id, $member->username, $member->id, $details);
        $this->alerts->send($member->id, $visitor->user?->summary(), AlertType::ProfileCleaned, 'user', $member->id, $alert);
        return true;
    }
}
