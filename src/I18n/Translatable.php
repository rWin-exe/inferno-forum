<?php

declare(strict_types=1);

namespace Inferno\I18n;

use Inferno\Layout\BlockEditor;
use Inferno\Permission\Permission;
use Inferno\Reaction\ReactionCatalogue;
use Inferno\Settings\Setting;
use Inferno\System\MaintenanceMode;
use Inferno\User\TitleLadder;

/**
 * What administrators name and write themselves, and can say in several
 * languages. Pages, legal documents and the texts of the interface have
 * their languages of their own.
 */
enum Translatable: string
{
    case Forum = 'forum';
    case Prefix = 'prefix';
    case ThreadField = 'thread_field';
    case ThreadFieldOption = 'thread_field_option';
    case Group = 'group';
    /** The titles members get by their message count; the id is that count. */
    case Title = 'title_ladder';
    case Trophy = 'trophy';
    case ProfileField = 'profile_field';
    case Reaction = 'reaction';
    case Notice = 'notice';
    /** The links of the menus. */
    case Menu = 'menu';
    /** The blocks around the forum list. */
    case Block = 'block';
    /** Settings that readers see; the id is 0, the field the setting's name. */
    case Setting = 'setting';

    /**
     * @return list<TranslatableField>
     */
    public function fields(): array
    {
        return match ($this) {
            self::Forum => [
                TranslatableField::line('title', 'posting.title', 150),
                TranslatableField::text('description', 'admin.description', 2000),
                TranslatableField::markdown('rules', 'admin.node_rules', 20_000),
                TranslatableField::text('thread_template', 'admin.node_thread_template', 10_000),
            ],
            self::Prefix => [TranslatableField::line('title', 'admin.prefix_title', 50)],
            self::ThreadField => [
                TranslatableField::line('title', 'thread_fields.title', 60),
                TranslatableField::line('description', 'thread_fields.description', 255),
                TranslatableField::line('unit', 'thread_fields.unit', 20),
            ],
            self::ThreadFieldOption => [TranslatableField::line('title', 'translations.option', 100)],
            self::Group => [
                TranslatableField::line('title', 'posting.title', 100),
                TranslatableField::line('user_title', 'admin.user_title', 100),
                TranslatableField::markdown('description', 'admin.group_description', 5000),
            ],
            self::Title => [TranslatableField::line('title', 'translations.title_from', TitleLadder::TITLE_MAX)],
            self::Trophy => [
                TranslatableField::line('title', 'admin.trophy_title', 100),
                TranslatableField::line('description', 'admin.trophy_description', 255),
            ],
            self::ProfileField => [
                TranslatableField::line('title', 'profile_fields.title', 60),
                TranslatableField::line('description', 'profile_fields.description', 255),
                TranslatableField::list('choices', 'profile_fields.choices', 5000),
            ],
            self::Reaction => [TranslatableField::line('title', 'reactions.name', ReactionCatalogue::MAX_TITLE)],
            self::Notice => [
                TranslatableField::line('title', 'admin.notice_title', 150),
                TranslatableField::markdown('message', 'admin.notice_message', 5000),
            ],
            self::Menu => [TranslatableField::line('title', 'layout.link_title', 60)],
            self::Block => [
                TranslatableField::line('title', 'posting.title', 100),
                TranslatableField::markdown('body', 'layout.text', BlockEditor::MAX_LENGTH),
            ],
            self::Setting => [
                TranslatableField::text(Setting::BoardDescription->value, 'admin.setting_board_description', 1000),
                TranslatableField::text(Setting::BoardClosedMessage->value, 'translations.closed_message', MaintenanceMode::MAX_MESSAGE),
                TranslatableField::line(Setting::RegistrationQuestion->value, 'admin.setting_registration_question', 255),
                TranslatableField::text(Setting::RegistrationAnswers->value, 'admin.setting_registration_answers', 1000),
            ],
        };
    }

    public function field(string $name): ?TranslatableField
    {
        return array_find($this->fields(), static fn (TranslatableField $field): bool => $field->name === $name);
    }

    /** The right to change these texts, in any language. */
    public function permission(): Permission
    {
        return match ($this) {
            self::Forum, self::Prefix, self::ThreadField, self::ThreadFieldOption => Permission::AdminNodes,
            self::Group, self::Title => Permission::AdminGroups,
            self::Trophy, self::ProfileField => Permission::AdminMembers,
            self::Reaction, self::Notice, self::Menu, self::Block, self::Setting => Permission::AdminSettings,
        };
    }

    /**
     * Those with a page of their own among the translations; options stand
     * below their field, titles by message count below the groups.
     *
     * @return list<self>
     */
    public static function pages(): array
    {
        return array_values(array_filter(self::cases(), static fn (self $type): bool => !in_array($type, [self::ThreadFieldOption, self::Title], true)));
    }

    /** The phrase that names its page, the same as that of the page where the originals are edited. */
    public function label(): string
    {
        return match ($this) {
            self::Forum => 'admin.nav_nodes',
            self::Prefix => 'admin.nav_prefixes',
            self::ThreadField, self::ThreadFieldOption => 'thread_fields.admin_title',
            self::Group, self::Title => 'admin.nav_groups',
            self::Trophy => 'admin.nav_trophies',
            self::ProfileField => 'profile_fields.admin_title',
            self::Reaction => 'reactions.admin_title',
            self::Notice => 'admin.nav_notices',
            self::Menu => 'layout.menus_title',
            self::Block => 'layout.blocks_title',
            self::Setting => 'admin.nav_settings',
        };
    }

    /** What the administration log calls it. */
    public function logTarget(): string
    {
        return match ($this) {
            self::Forum => 'node',
            self::ThreadFieldOption => 'thread_field',
            self::Setting => '',
            default => $this->value,
        };
    }
}
