<?php

declare(strict_types=1);

namespace Inferno\Tests\Support;

use Inferno\Database\Connection;
use Override;

/**
 * A small website with WordPress, bbPress 2.6 and BuddyPress, and content for
 * each of the importer's rules.
 */
final class BbpressFixture extends WordPressFixture
{
    /** What bbPress and its plugins use besides. */
    protected const array OWN = [
        'terms' => 'term_id INTEGER PRIMARY KEY, name VARCHAR(200), slug VARCHAR(200)',
        'term_taxonomy' => 'term_taxonomy_id INTEGER PRIMARY KEY, term_id INTEGER, taxonomy VARCHAR(32)',
        'term_relationships' => 'object_id INTEGER, term_taxonomy_id INTEGER, PRIMARY KEY (object_id, term_taxonomy_id)',
        'termmeta' => 'meta_id INTEGER PRIMARY KEY, term_id INTEGER, meta_key VARCHAR(255), meta_value TEXT',
        'ulike_forums' => 'id INTEGER PRIMARY KEY, topic_id INTEGER, date_time DATETIME, user_id VARCHAR(100), status VARCHAR(30)',
    ];

    /** @param string $prefix of the website with the forums: "wp_" is the first of the network, "wp_2_" its second */
    public static function create(string $prefix = 'wp_'): self
    {
        $fixture = new self(self::newDirectory('bbpress'), $prefix);
        $uploads = $fixture->uploads();
        foreach ([$uploads . '/2023/11', $fixture->directory . '/board/wp-content/uploads/avatars/2', $fixture->directory . '/target'] as $directory) {
            mkdir($directory, 0o777, true);
        }
        $image = imagecreatetruecolor(64, 48);
        imagefilledrectangle($image, 0, 0, 63, 47, (int) imagecolorallocate($image, 40, 120, 200));
        foreach (['tent.jpg', 'tent-scaled.jpg', 'tent-300x200.jpg', 'lake-150x150.jpg', 'face.jpg'] as $name) {
            imagejpeg($image, "{$uploads}/2023/11/{$name}");
        }
        file_put_contents("{$uploads}/2023/11/packing-list.txt", "tent\nstove\n");
        $square = imagecreatetruecolor(96, 96);
        imagejpeg($square, $fixture->directory . '/board/wp-content/uploads/avatars/2/1699999999-bpfull.jpg');
        imagejpeg($square, $fixture->directory . '/board/wp-content/uploads/avatars/2/1699999999-bpthumb.jpg');
        $fixture->write($fixture->connection());
        return $fixture;
    }

    #[Override]
    protected function fill(Connection $db): void
    {
        $this->people($db);
        $this->website($db);
        $this->forums($db);
        $this->topics($db);
        $this->replies($db);
        $this->community($db);
    }

    private function people(Connection $db): void
    {
        $bcrypt = '$wp' . password_hash(base64_encode(hash_hmac('sha384', 'Mira-pass-1234', 'wp-sha384', true)), PASSWORD_BCRYPT, ['cost' => 4]);
        $this->person($db, 1, 'root', 'Admin', '*', ['administrator', 'bbp_keymaster']);
        $this->person($db, 2, 'mira_login', 'Mira B.', $bcrypt, ['subscriber', 'bbp_participant'], ['user_url' => 'https://mira.example/', 'user_email' => 'Mira@old.example']);
        // phpass, of the password "it's "5\", which WordPress saw with backslashes.
        $this->person($db, 3, 'jonas', 'Jonas', '$P$BuZ9x8sQ21Gmf35Sr.wr0puplda4Zl0', ['editor', 'bbp_moderator']);
        $this->person($db, 4, 'lena', 'Lena', md5('Lena-pass-1234'), ['subscriber', 'bbp_spectator']);
        $this->person($db, 5, 'ben', 'Ben', '*', ['subscriber', 'bbp_blocked']);
        // A customer of the website's shop, and a spammer: the forum knows nothing of theirs.
        $this->person($db, 6, 'shopper', 'Shopper', '*', ['customer']);
        $this->person($db, 7, 'pills', 'Cheap pills', '*', ['bbp_participant'], ['spam' => 1]);
        $this->person($db, 8, 'olga', 'Olga', '*', ['bbp_participant'], ['user_status' => 2]);
        // From a MyBB forum that moved to bbPress, and not here since; known by an e-mail address.
        $this->person($db, 9, 'paul@old.example', 'paul@old.example', '', ['bbp_participant'], ['user_email' => 'paul@old.example', 'user_nicename' => 'paulold-example']);
        $this->userMeta($db, 9, '_bbp_class', 'MyBB');
        $this->userMeta($db, 9, '_bbp_password', ['hash' => md5(md5('salt') . md5('Paul-pass-1234')), 'salt' => 'salt']);
        // Wrote before bbPress gave roles.
        $this->person($db, 10, 'tara', 'Tara', '*', ['subscriber']);
        $this->person($db, 11, 'uli', 'Uli', '*', ['bbp_participant'], ['user_status' => 1]);
        $this->person($db, 12, 'nina', 'Nina', '*', ['bbp_participant']);
        $this->userMeta($db, 2, 'description', "I like tents &amp; stars.\nAnd <em>rain</em>.");
        $this->userMeta($db, 2, 'signature', '<strong>Cheers</strong>, Mira');
        $this->userMeta($db, 2, 'locale', 'de_DE');
        $this->userMeta($db, 2, 'last_activity', self::date(self::NOW + 900));
        $this->userMeta($db, 3, 'simple_local_avatar', ['media_id' => 73, 'full' => self::SITE . '/wp-content/' . ltrim(substr($this->uploads(), strlen($this->directory . '/board/wp-content')), '/') . '/2023/11/face.jpg']);
        $this->add($db, 'sitemeta', ['site_id' => 1, 'meta_key' => 'active_sitewide_plugins', 'meta_value' => serialize(['buddypress/bp-loader.php' => self::NOW])]);
        $this->add($db, 'sitemeta', ['site_id' => 1, 'meta_key' => 'illegal_names', 'meta_value' => serialize(['www', 'web', 'root', 'campmaster'])]);
        $this->add($db, 'sitemeta', ['site_id' => 1, 'meta_key' => 'banned_email_domains', 'meta_value' => serialize(['spam.example'])]);
    }

    private function website(Connection $db): void
    {
        foreach ([
            'siteurl' => self::SITE, 'home' => 'https://www.camp.example', 'use_smilies' => 1, 'timezone_string' => self::ZONE, 'WPLANG' => '', 'secret_key' => 'top-secret-value',
            'active_plugins' => ['bbpress/bbpress.php', 'gd-bbpress-tools/gd-bbpress-tools.php', 'simple-local-avatars/simple-local-avatars.php', 'wp-ulike/wp-ulike.php'],
            '_bbp_db_version' => 264, '_bbp_super_sticky_topics' => [41], 'bp-pages' => ['members' => 10, 'groups' => 11],
            'bp-active-components' => ['xprofile' => '1', 'messages' => '1', 'groups' => '1', 'activity' => '1', 'friends' => '1'],
        ] as $name => $value) {
            $this->option($db, $name, $value);
        }
        $this->post($db, 10, 'page', 'People', '', 1, self::NOW - 900 * 86400);
        $this->post($db, 11, 'page', 'Groups', '', 1, self::NOW - 900 * 86400);
        // The website's own articles are none of the forum's.
        $this->post($db, 12, 'post', 'Hello world', 'Welcome to WordPress.', 1, self::NOW - 900 * 86400);
        $this->post($db, 13, 'revision', 'Hello world', 'Welcome!', 1, self::NOW - 899 * 86400, ['post_parent' => 12, 'post_status' => 'inherit', 'post_name' => '12-revision-v1']);
        $this->add($db, 'terms', ['term_id' => 1, 'name' => 'News', 'slug' => 'news'], ['term_id' => 2, 'name' => 'Rain &amp; wind', 'slug' => 'rain-wind'], ['term_id' => 3, 'name' => 'lakes', 'slug' => 'lakes']);
        $this->add($db, 'term_taxonomy', ['term_taxonomy_id' => 1, 'term_id' => 1, 'taxonomy' => 'category'], ['term_taxonomy_id' => 2, 'term_id' => 2, 'taxonomy' => 'topic-tag'], ['term_taxonomy_id' => 3, 'term_id' => 3, 'taxonomy' => 'topic-tag']);
    }

    private function forums(Connection $db): void
    {
        foreach ([
            [20, 'Community', '', 0, 'publish', 1], [21, 'General &amp; more', 'Everything <strong>else</strong>', 20, 'publish', 2], [22, 'Members', '', 20, 'private', 1], [23, 'Team', '', 0, 'hidden', 2],
            [24, 'Archive', '', 0, 'publish', 3], [25, 'Old news', '', 24, 'publish', 0], [26, 'Group forums', '', 0, 'publish', 4], [27, 'Campers', '', 26, 'publish', 0], [28, 'Climbers', '', 26, 'private', 0],
            [29, 'Climbing gear', '', 28, 'publish', 0], [31, 'Gone', '', 0, 'trash', 9],
        ] as [$id, $title, $text, $parent, $status, $order]) {
            $this->post($db, $id, 'forum', $title, $text, 1, self::NOW - 800 * 86400, ['post_parent' => $parent, 'post_status' => $status, 'menu_order' => $order]);
        }
        foreach ([20, 26] as $category) {
            $this->postMeta($db, $category, '_bbp_forum_type', 'category');
        }
        $this->postMeta($db, 21, '_bbp_sticky_topics', [40]);
        $this->postMeta($db, 21, '_bbp_moderator_id', 2);
        $this->postMeta($db, 24, '_bbp_status', 'closed');
        $this->postMeta($db, 27, '_bbp_group_ids', [1]);
        $this->postMeta($db, 28, '_bbp_group_ids', [2]);
    }

    private function topics(Connection $db): void
    {
        $uploads = self::SITE . substr($this->uploads(), strlen($this->directory . '/board'));
        $this->post($db, 40, 'topic', 'Where do you camp? &amp; why', "We were at the lake :)\r\n\r\n<img src=\"{$uploads}/2023/11/tent-300x200.jpg\" alt=\"Our tent\">\n<img src='{$uploads}/2023/11/lake-150x150.jpg'>\n@jonas knows <code>&lt;b&gt;</code> &amp; [b]more[/b].", 2, self::NOW, ['post_parent' => 21]);
        $this->postMeta($db, 40, '_bbp_author_ip', '203.0.113.7');
        $this->postMeta($db, 40, '_bbp_revision_log', [81 => ['author' => 2, 'reason' => 'A typo'], 82 => ['author' => 3, 'reason' => '']]);
        $this->post($db, 80, 'revision', 'Where do you camp?', 'We wer at the lake', 2, self::NOW + 10, ['post_parent' => 40, 'post_status' => 'inherit', 'post_name' => '40-revision-v1']);
        $this->post($db, 81, 'revision', 'Where do you camp?', 'We were at <em>the</em> lake', 2, self::NOW + 60, ['post_parent' => 40, 'post_status' => 'inherit', 'post_name' => '40-revision-v1']);
        $this->post($db, 82, 'revision', 'Where do you camp?', 'As it is now', 3, self::NOW + 120, ['post_parent' => 40, 'post_status' => 'inherit', 'post_name' => '40-revision-v1']);
        $this->post($db, 83, 'revision', 'Where do you camp?', 'Not saved', 2, self::NOW + 130, ['post_parent' => 40, 'post_status' => 'inherit', 'post_name' => '40-autosave-v1']);
        foreach ([[70, 40, 'tent-scaled.jpg'], [71, 40, 'packing-list.txt'], [72, 60, 'missing.pdf'], [73, 0, 'face.jpg'], [74, 46, 'packing-list.txt']] as [$id, $parent, $file]) {
            $this->post($db, $id, 'attachment', $file, '', 2, self::NOW, ['post_parent' => $parent, 'post_status' => 'inherit']);
            $this->postMeta($db, $id, '_wp_attached_file', "2023/11/{$file}");
        }
        $this->post($db, 41, 'topic', 'Welcome', 'Read this first.', 1, self::NOW - 700 * 86400, ['post_parent' => 21]);
        // The date in UTC is missing: the website's own says when.
        $this->post($db, 42, 'topic', 'Closed for now', 'Enough said.', 3, self::NOW - 100, ['post_parent' => 21, 'post_status' => 'closed', 'post_date_gmt' => '0000-00-00 00:00:00']);
        $this->post($db, 43, 'topic', 'From a guest', 'May I?', 0, self::NOW + 200, ['post_parent' => 21, 'post_status' => 'pending', 'post_name' => '']);
        $this->postMeta($db, 43, '_bbp_anonymous_name', 'Anna &amp; Tom');
        $this->postMeta($db, 43, '_bbp_anonymous_email', 'anna@secret.example');
        $this->post($db, 44, 'topic', 'Thrown away', 'Oh no.', 2, self::NOW + 300, ['post_parent' => 21, 'post_status' => 'trash', 'post_name' => 'thrown-away__trashed']);
        $this->postMeta($db, 44, '_wp_trash_meta_status', 'closed');
        $this->postMeta($db, 44, '_wp_trash_meta_time', self::NOW + 500);
        $this->postMeta($db, 44, '_bbp_pre_trashed_replies', [66]);
        $this->post($db, 45, 'topic', 'Between us', 'A private matter.', 2, self::NOW + 400, ['post_parent' => 21]);
        $this->postMeta($db, 45, '_bbp_topic_is_private', 1);
        $this->post($db, 46, 'topic', 'New year', 'Happy <strong>2096</strong>!', 1, 3_976_214_400, ['post_parent' => 21, 'post_status' => 'future']);
        $this->post($db, 47, 'topic', 'Nowhere', 'In no forum.', 10, self::NOW + 500);
        $this->post($db, 48, 'topic', 'Pills', 'Buy now', 7, self::NOW, ['post_parent' => 21, 'post_status' => 'spam']);
        $this->post($db, 49, 'topic', 'Lost', 'Its forum is gone.', 2, self::NOW, ['post_parent' => 31]);
        $this->post($db, 50, 'topic', 'Next trip', 'Who comes along?', 2, self::NOW + 600, ['post_parent' => 27]);
        $this->post($db, 51, 'topic', 'North face', 'In winter.', 12, self::NOW + 700, ['post_parent' => 29]);
        $this->post($db, 52, 'topic', 'Farewell', 'I am off.', 8, self::NOW - 600 * 86400, ['post_parent' => 25]);
        $this->add($db, 'term_relationships', ['object_id' => 12, 'term_taxonomy_id' => 1], ['object_id' => 40, 'term_taxonomy_id' => 2], ['object_id' => 40, 'term_taxonomy_id' => 3], ['object_id' => 46, 'term_taxonomy_id' => 3]);
        foreach ([[40, 3], [40, 1], [21, 2], [22, 12], [50, 3]] as [$post, $user]) {
            $this->postMeta($db, $post, '_bbp_subscription', $user);
        }
        $this->postMeta($db, 40, '_bbp_favorite', 12);
        // From before 2.6, and no longer true.
        $this->userMeta($db, 12, $this->prefix . '_bbp_subscriptions', '41,42');
    }

    private function replies(Connection $db): void
    {
        $this->post($db, 60, 'reply', 'Reply To: Where do you camp?', "[quote quote=40]at the lake[/quote]\nWhich one, @mira-b?", 3, self::NOW + 1000, ['post_parent' => 40, 'post_name' => '60']);
        $this->post($db, 61, 'reply', 'Reply To: Where do you camp?', 'The blue one.', 0, self::NOW + 1100, ['post_parent' => 40, 'post_name' => '61']);
        $this->postMeta($db, 61, '_bbp_anonymous_name', 'Anna');
        $this->post($db, 62, 'reply', 'Reply To: Where do you camp?', 'My number is 555-0100.', 12, self::NOW + 1200, ['post_parent' => 40, 'post_name' => '62']);
        $this->postMeta($db, 62, '_bbp_reply_is_private', 1);
        $this->post($db, 63, 'reply', 'Reply To: Where do you camp?', 'Waits.', 10, self::NOW + 1300, ['post_parent' => 40, 'post_name' => '63', 'post_status' => 'pending']);
        $this->post($db, 64, 'reply', 'Reply To: Where do you camp?', 'Rude.', 2, self::NOW + 1400, ['post_parent' => 40, 'post_name' => '64', 'post_status' => 'trash']);
        $this->postMeta($db, 64, '_wp_trash_meta_time', self::NOW + 1450);
        $this->post($db, 65, 'reply', 'Reply To: Where do you camp?', 'Pills', 7, self::NOW + 1500, ['post_parent' => 40, 'post_name' => '65', 'post_status' => 'spam']);
        $this->post($db, 66, 'reply', 'Reply To: Thrown away', 'Pity.', 3, self::NOW + 350, ['post_parent' => 44, 'post_name' => '66', 'post_status' => 'trash']);
        $this->post($db, 67, 'reply', 'Reply To: Thrown away', 'Deleted before.', 3, self::NOW + 360, ['post_parent' => 44, 'post_name' => '67', 'post_status' => 'trash']);
        $this->post($db, 68, 'reply', 'Reply To: Where do you camp?', 'Nice.', 11, self::NOW + 1600, ['post_parent' => 40, 'post_name' => '68']);
        // An older topic merged into this one.
        $this->post($db, 39, 'reply', 'Lakes', 'Older than the topic.', 12, self::NOW - 5000, ['post_parent' => 40, 'post_name' => 'lakes']);
        $this->post($db, 69, 'reply', 'Reply To: Lost', 'Lost, too.', 2, self::NOW, ['post_parent' => 49, 'post_name' => '69']);
        foreach ([[1, 40, 3, 'like'], [2, 40, 2, 'like'], [3, 60, 2, 'like'], [4, 60, 12, 'unlike'], [5, 60, '3232235777', 'like']] as [$id, $post, $user, $status]) {
            $this->add($db, 'ulike_forums', ['id' => $id, 'topic_id' => $post, 'date_time' => self::date(self::NOW + 2000, self::ZONE), 'user_id' => $user, 'status' => $status]);
        }
        $this->add($db, 'social_users', ['ID' => 2, 'type' => 'google', 'identifier' => '1234']);
    }

    private function community(Connection $db): void
    {
        $date = self::date(self::NOW);
        $this->add(
            $db,
            'bp_groups',
            ['id' => 1, 'creator_id' => 2, 'name' => 'Camper\\\'s &amp; friends', 'slug' => 'campers', 'description' => 'For <strong>everybody</strong>.', 'status' => 'public'],
            ['id' => 2, 'creator_id' => 12, 'name' => 'Climbers', 'slug' => 'climbers', 'description' => 'Ask @nina.', 'status' => 'private'],
            ['id' => 3, 'creator_id' => 1, 'name' => 'Surprise', 'slug' => 'surprise', 'description' => '', 'status' => 'hidden'],
        );
        foreach ([[1, 2, 1, 0, 1, 0, 0, 0, ''], [1, 3, 0, 1, 1, 0, 0, 0, ''], [1, 9, 0, 0, 1, 1, 0, 0, ''], [2, 12, 1, 0, 1, 0, 0, 0, ''], [2, 9, 0, 0, 0, 0, 0, 0, 'Please let me in'], [3, 1, 1, 0, 1, 0, 0, 0, ''], [3, 10, 0, 0, 0, 0, 1, 1, '']] as [$group, $user, $admin, $mod, $confirmed, $banned, $inviter, $sent, $note]) {
            $this->add($db, 'bp_groups_members', ['group_id' => $group, 'user_id' => $user, 'is_admin' => $admin, 'is_mod' => $mod, 'is_confirmed' => $confirmed, 'is_banned' => $banned, 'inviter_id' => $inviter, 'invite_sent' => $sent, 'comments' => $note, 'date_modified' => $date]);
        }
        $this->add(
            $db,
            'bp_invitations',
            ['id' => 1, 'user_id' => 10, 'inviter_id' => 0, 'class' => 'BP_Groups_Invitation_Manager', 'item_id' => 2, 'type' => 'request', 'content' => 'I climb, too', 'date_modified' => $date],
            ['id' => 2, 'user_id' => 2, 'inviter_id' => 12, 'class' => 'BP_Groups_Invitation_Manager', 'item_id' => 2, 'type' => 'invite', 'content' => '', 'date_modified' => $date, 'invite_sent' => 1],
            ['id' => 3, 'user_id' => 0, 'inviter_id' => 2, 'invitee_email' => 'nina@old.example', 'class' => 'BP_Members_Invitation_Manager', 'item_id' => 0, 'type' => 'invite', 'content' => '', 'date_modified' => $date, 'invite_sent' => 1, 'accepted' => 1],
        );
        $this->userMeta($db, 12, 'accepted_members_invitation', 3);
        $this->add($db, 'bp_xprofile_groups', ['id' => 1, 'name' => 'Base', 'group_order' => 1], ['id' => 2, 'name' => 'Camping', 'group_order' => 0]);
        foreach ([
            [1, 1, 0, 'textbox', 'Name', 1, 0], [2, 1, 0, 'textbox', 'Location', 0, 1], [3, 2, 0, 'selectbox', 'Tent', 1, 0], [4, 2, 3, 'option', 'Dome', 0, 0], [5, 2, 3, 'option', 'It\\\'s a tunnel', 0, 0], [6, 2, 0, 'checkbox', 'Cooks', 0, 1],
            [7, 2, 6, 'option', 'Pasta', 0, 0], [8, 2, 6, 'option', 'Rice &amp; beans', 0, 0], [9, 1, 0, 'datebox', 'Camping since', 0, 2], [10, 1, 0, 'textarea', 'Remarks', 0, 3], [11, 1, 0, 'telephone', 'Phone', 0, 4], [12, 1, 0, 'wordpress-biography', 'Bio', 0, 5],
        ] as [$id, $group, $parent, $type, $name, $required, $order]) {
            $this->add($db, 'bp_xprofile_fields', ['id' => $id, 'group_id' => $group, 'parent_id' => $parent, 'type' => $type, 'name' => $name, 'description' => $id === 3 ? 'What you <em>sleep</em> in' : '', 'is_required' => $required, 'field_order' => $parent === 0 ? $order : 0, 'option_order' => $parent === 0 ? 0 : $id]);
        }
        foreach ([[2, 'default_visibility', 'public'], [6, 'default_visibility', 'loggedin'], [11, 'default_visibility', 'adminsonly'], [10, 'allow_custom_visibility', 'disabled']] as [$field, $key, $value]) {
            $this->add($db, 'bp_xprofile_meta', ['object_id' => $field, 'object_type' => 'field', 'meta_key' => $key, 'meta_value' => $value]);
        }
        foreach ([
            [1, 2, 'Mira B.'], [2, 2, 'Hamburg'], [3, 2, 'It\\\'s a tunnel'], [6, 2, serialize(['Pasta', 'Rice &amp; beans'])], [9, 2, '2011-06-01 00:00:00'], [10, 2, "Hello\n\nthere"], [11, 2, '555-0100'],
            [2, 12, 'A secret place'], [6, 12, serialize([])], [10, 12, 'Said to all'], [2, 6, 'Shopville'],
        ] as [$field, $user, $value]) {
            $this->add($db, 'bp_xprofile_data', ['field_id' => $field, 'user_id' => $user, 'value' => $value, 'last_updated' => $date]);
        }
        // Only friends see where Nina lives; about her remarks she has no choice.
        $this->userMeta($db, 12, 'bp_xprofile_visibility_levels', [2 => 'friends', 10 => 'adminsonly']);
        $this->add(
            $db,
            'bp_messages_messages',
            ['id' => 1, 'thread_id' => 7, 'sender_id' => 2, 'subject' => 'Lake &amp; tent', 'message' => 'It\\\'s <strong>on</strong>?', 'date_sent' => $date],
            ['id' => 2, 'thread_id' => 7, 'sender_id' => 3, 'subject' => 'Re: Lake &amp; tent', 'message' => 'Yes.', 'date_sent' => self::date(self::NOW + 60)],
            ['id' => 3, 'thread_id' => 8, 'sender_id' => 2, 'subject' => 'Shop', 'message' => 'Hello?', 'date_sent' => $date],
        );
        foreach ([[7, 2, 1, 0], [7, 3, 0, 1], [7, 12, 0, 0], [8, 2, 0, 0], [8, 6, 1, 0]] as [$thread, $user, $unread, $deleted]) {
            $this->add($db, 'bp_messages_recipients', ['thread_id' => $thread, 'user_id' => $user, 'unread_count' => $unread, 'is_deleted' => $deleted]);
        }
        $this->add($db, 'bp_messages_meta', ['message_id' => 2, 'meta_key' => 'starred_by_user', 'meta_value' => '12']);
        foreach ([
            [1, 2, 'activity', 'activity_update', 'Off to the lake with <a class="bp-suggestions-mention" href="https://camp.example/members/jonas/" rel="nofollow">@jonas</a>', 0, 0], [2, 3, 'activity', 'activity_comment', 'Yes!', 0, 0],
            [3, 7, 'activity', 'activity_update', 'Pills', 0, 1], [4, 12, 'groups', 'activity_update', 'In the group', 0, 0], [5, 12, 'activity', 'activity_update', 'Hidden', 1, 0], [6, 2, 'members', 'last_activity', '', 0, 0],
        ] as [$id, $user, $component, $type, $content, $hidden, $spam]) {
            $this->add($db, 'bp_activity', ['id' => $id, 'user_id' => $user, 'component' => $component, 'type' => $type, 'content' => $content, 'date_recorded' => $date, 'hide_sitewide' => $hidden, 'is_spam' => $spam]);
        }
        $this->add($db, 'bp_friends', ['initiator_user_id' => 2, 'friend_user_id' => 3, 'is_confirmed' => 1], ['initiator_user_id' => 2, 'friend_user_id' => 12, 'is_confirmed' => 0]);
        $this->add($db, 'bp_follow', ['leader_id' => 2, 'follower_id' => 12, 'follow_type' => '', 'date_recorded' => $date], ['leader_id' => 1, 'follower_id' => 12, 'follow_type' => 'blogs', 'date_recorded' => $date]);
    }

    /** What bbPress 2.7 adds: tags members follow, and e-mails they do not want. */
    public function later(?Connection $db = null): void
    {
        $db ??= $this->connection();
        $this->option($db, '_bbp_db_version', 271);
        $this->add($db, 'termmeta', ['term_id' => 3, 'meta_key' => '_bbp_subscription', 'meta_value' => '3'], ['term_id' => 1, 'meta_key' => '_bbp_subscription', 'meta_value' => '3']);
        $this->userMeta($db, 3, '_bbp_notification_preferences', ['subscriptions:post:topic' => false, 'mentions' => true]);
    }
}
