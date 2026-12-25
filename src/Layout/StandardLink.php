<?php

declare(strict_types=1);

namespace Inferno\Layout;

/** The pages of the board a menu can lead to by name, with the wording, the address and the rights the board gives them. */
enum StandardLink: string
{
    case Forums = 'forums';
    case WhatsNew = 'whats_new';
    case Popular = 'popular';
    case Unanswered = 'unanswered';
    case Featured = 'featured';
    case Tags = 'tags';
    case Members = 'members';
    case Online = 'online';
    case Team = 'team';
    case Groups = 'groups';
    case Search = 'search';
    case Terms = 'terms';
    case Privacy = 'privacy';
    case Contact = 'contact';
    case Formatting = 'formatting';

    public function phrase(): string
    {
        return match ($this) {
            self::Forums => 'common.forums',
            self::WhatsNew => 'common.whats_new',
            self::Popular => 'forum.popular_tab',
            self::Unanswered => 'forum.unanswered_tab',
            self::Featured => 'featured.title',
            self::Tags => 'tags.title',
            self::Members => 'common.members',
            self::Online => 'common.online_now',
            self::Team => 'members.staff_nav',
            self::Groups => 'groups.title',
            self::Search => 'common.search',
            self::Terms => 'legal.title_terms',
            self::Privacy => 'legal.title_privacy',
            self::Contact => 'contact.link',
            self::Formatting => 'help.editor_link',
        };
    }

    public function icon(): string
    {
        return match ($this) {
            self::Forums => 'messages',
            self::WhatsNew => 'zap',
            self::Popular => 'flame',
            self::Unanswered => 'question',
            self::Featured => 'star',
            self::Tags => 'hash',
            self::Members => 'users',
            self::Online => 'activity',
            self::Team => 'shield',
            self::Groups => 'users',
            self::Search => 'search',
            self::Terms, self::Privacy => 'scroll',
            self::Contact => 'mail',
            self::Formatting => 'book',
        };
    }

    /**
     * The routes on which the link is the current one. A page that has a
     * link of its own in the menu belongs to that one instead (Menu).
     *
     * @return list<string>
     */
    public function routes(): array
    {
        return match ($this) {
            self::Forums => ['forums', 'forum', 'thread', 'thread.create'],
            self::WhatsNew => ['whats-new'],
            self::Popular => ['whats-new#popular'],
            self::Unanswered => ['whats-new#unanswered'],
            self::Featured => ['featured'],
            self::Tags => ['tags', 'tag'],
            self::Members => ['members', 'member', 'online', 'staff', 'groups', 'group'],
            self::Online => ['online'],
            self::Team => ['staff'],
            self::Groups => ['groups', 'group'],
            self::Search => ['search'],
            self::Terms => ['legal.terms'],
            self::Privacy => ['legal.privacy'],
            self::Contact => ['contact'],
            self::Formatting => ['help.formatting'],
        };
    }
}
