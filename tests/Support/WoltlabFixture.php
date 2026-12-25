<?php

declare(strict_types=1);

namespace Inferno\Tests\Support;

use Closure;
use Inferno\Database\Connection;

/**
 * A small forum of WoltLab's in SQLite, written for the importer's tests from
 * what is publicly known about its tables: only those and the columns the
 * importer reads, and content that exercises each of its rules. Version 6 is
 * WoltLab Suite Forum, the others are Burning Board; all hold the same but
 * for what only some of them have.
 */
final class WoltlabFixture
{
    public const int NOW = 1_700_000_000;
    public const string PASSWORD = 'Sparrow & "Kettle" 7!';

    /** What tables hold is told apart by numbers, which every installation gives anew. */
    private const array TYPES = [
        10 => ['acl', 'com.woltlab.wbb.board'], 11 => ['label.objectType', 'com.woltlab.wbb.board'], 12 => ['label.object', 'com.woltlab.wbb.thread'], 13 => ['tagging.taggableObject', 'com.woltlab.wbb.thread'],
        14 => ['attachment.objectType', 'com.woltlab.wbb.post'], 15 => ['attachment.objectType', 'com.woltlab.wcf.conversation.message'], 16 => ['poll', 'com.woltlab.wbb.post'], 17 => ['like.likeableObject', 'com.woltlab.wbb.likeablePost'],
        18 => ['comment.commentableContent', 'com.woltlab.wcf.user.profileComment'], 19 => ['user.objectWatch', 'com.woltlab.wbb.thread'], 20 => ['user.objectWatch', 'com.woltlab.wbb.board'], 21 => ['edit.historySavingObject', 'com.woltlab.wbb.post'],
        22 => ['modifiableContent', 'com.woltlab.wbb.thread'], 23 => ['modifiableContent', 'com.woltlab.wbb.post'], 24 => ['moderation.report', 'com.woltlab.wbb.post'], 25 => ['moderation.report', 'com.woltlab.wcf.user'],
        26 => ['acl.simple', 'com.woltlab.wcf.page'], 27 => ['moderation.report', 'com.woltlab.wcf.conversation.message'],
    ];

    /** Members and what else all applications share, since version 4: table => its columns, as SQLite and MariaDB both take them. */
    private const array CORE = [
        'package' => 'packageID INTEGER PRIMARY KEY, package VARCHAR(191), packageVersion VARCHAR(255)',
        'application' => 'packageID INTEGER PRIMARY KEY, domainName VARCHAR(255), domainPath VARCHAR(255)',
        'option' => 'optionID INTEGER PRIMARY KEY, optionName VARCHAR(191), optionValue TEXT',
        'language' => 'languageID INTEGER PRIMARY KEY, languageCode VARCHAR(20), isDefault INTEGER DEFAULT 0',
        'language_item' => 'languageItemID INTEGER PRIMARY KEY, languageID INTEGER, languageItem VARCHAR(191), languageItemValue TEXT, languageCustomItemValue TEXT, languageUseCustomValue INTEGER DEFAULT 0',
        'object_type_definition' => 'definitionID INTEGER PRIMARY KEY, definitionName VARCHAR(191)',
        'object_type' => 'objectTypeID INTEGER PRIMARY KEY, definitionID INTEGER, objectType VARCHAR(191)',
        'user_group' => 'groupID INTEGER PRIMARY KEY, groupName VARCHAR(255), groupDescription TEXT, groupType INTEGER, userOnlineMarking VARCHAR(255)',
        'user_group_option' => 'optionID INTEGER PRIMARY KEY, optionName VARCHAR(191)',
        'user_group_option_value' => 'groupID INTEGER, optionID INTEGER, optionValue TEXT, PRIMARY KEY (groupID, optionID)',
        'user_group_leader' => 'groupID INTEGER, leaderID INTEGER, PRIMARY KEY (groupID, leaderID)',
        'user_to_group' => 'userID INTEGER, groupID INTEGER, PRIMARY KEY (userID, groupID)',
        'user' => "userID INTEGER PRIMARY KEY, username VARCHAR(100), email VARCHAR(191), password VARCHAR(255) DEFAULT 'invalid:', languageID INTEGER DEFAULT 0, registrationDate INTEGER, banned INTEGER DEFAULT 0, banReason TEXT, banExpires INTEGER DEFAULT 0, activationCode INTEGER DEFAULT 0, lastUsernameChange INTEGER DEFAULT 0, oldUsername VARCHAR(255) DEFAULT '', avatarID INTEGER, disableAvatar INTEGER DEFAULT 0, disableAvatarExpires INTEGER DEFAULT 0, signature TEXT, signatureEnableHtml INTEGER DEFAULT 0, disableSignature INTEGER DEFAULT 0, disableSignatureExpires INTEGER DEFAULT 0, lastActivityTime INTEGER DEFAULT 0, userTitle VARCHAR(255) DEFAULT '', authData VARCHAR(191) DEFAULT ''",
        'user_avatar' => 'avatarID INTEGER PRIMARY KEY, avatarExtension VARCHAR(7), userID INTEGER, fileHash VARCHAR(40)',
        'user_option' => 'optionID INTEGER PRIMARY KEY, optionName VARCHAR(191), categoryName VARCHAR(191), optionType VARCHAR(255), selectOptions TEXT, required INTEGER DEFAULT 0, visible INTEGER DEFAULT 0, showOrder INTEGER DEFAULT 0, isDisabled INTEGER DEFAULT 0, labeledUrl TEXT',
        'user_option_category' => 'categoryID INTEGER PRIMARY KEY, categoryName VARCHAR(191), parentCategoryName VARCHAR(191)',
        'user_ignore' => 'ignoreID INTEGER PRIMARY KEY, userID INTEGER, ignoreUserID INTEGER, time INTEGER',
        'user_follow' => 'followID INTEGER PRIMARY KEY, userID INTEGER, followUserID INTEGER, time INTEGER',
        'user_rank' => 'rankID INTEGER PRIMARY KEY, requiredPoints INTEGER, rankTitle VARCHAR(255)',
        'acl_option' => 'optionID INTEGER PRIMARY KEY, objectTypeID INTEGER, optionName VARCHAR(191)',
        'acl_option_to_group' => 'optionID INTEGER, objectID INTEGER, groupID INTEGER, optionValue INTEGER, PRIMARY KEY (optionID, objectID, groupID)',
        'acl_option_to_user' => 'optionID INTEGER, objectID INTEGER, userID INTEGER, optionValue INTEGER, PRIMARY KEY (optionID, objectID, userID)',
        'label_group' => 'groupID INTEGER PRIMARY KEY, forceSelection INTEGER DEFAULT 0',
        'label' => 'labelID INTEGER PRIMARY KEY, groupID INTEGER, label VARCHAR(80), cssClassName VARCHAR(255), showOrder INTEGER DEFAULT 0',
        'label_group_to_object' => 'groupID INTEGER, objectTypeID INTEGER, objectID INTEGER, PRIMARY KEY (groupID, objectTypeID, objectID)',
        'label_object' => 'labelID INTEGER, objectTypeID INTEGER, objectID INTEGER, PRIMARY KEY (labelID, objectTypeID, objectID)',
        'tag' => 'tagID INTEGER PRIMARY KEY, name VARCHAR(191)',
        'tag_to_object' => 'objectID INTEGER, tagID INTEGER, objectTypeID INTEGER, PRIMARY KEY (objectTypeID, objectID, tagID)',
        'attachment' => "attachmentID INTEGER PRIMARY KEY, objectTypeID INTEGER, objectID INTEGER, userID INTEGER, filename VARCHAR(255) DEFAULT '', fileHash VARCHAR(40) DEFAULT '', downloads INTEGER DEFAULT 0, uploadTime INTEGER DEFAULT 0",
        'poll' => 'pollID INTEGER PRIMARY KEY, objectTypeID INTEGER, objectID INTEGER, question VARCHAR(255), time INTEGER, endTime INTEGER DEFAULT 0, isChangeable INTEGER DEFAULT 0, resultsRequireVote INTEGER DEFAULT 0, maxVotes INTEGER DEFAULT 1',
        'poll_option' => 'optionID INTEGER PRIMARY KEY, pollID INTEGER, optionValue VARCHAR(255), showOrder INTEGER DEFAULT 0',
        'poll_option_vote' => 'pollID INTEGER, optionID INTEGER, userID INTEGER, PRIMARY KEY (pollID, optionID, userID)',
        'like' => 'likeID INTEGER PRIMARY KEY, objectID INTEGER, objectTypeID INTEGER, userID INTEGER, time INTEGER, likeValue INTEGER',
        'comment' => 'commentID INTEGER PRIMARY KEY, objectTypeID INTEGER, objectID INTEGER, time INTEGER, userID INTEGER, username VARCHAR(100), message TEXT',
        'comment_response' => 'responseID INTEGER PRIMARY KEY, commentID INTEGER, message TEXT',
        'modification_log' => 'logID INTEGER PRIMARY KEY, objectTypeID INTEGER, objectID INTEGER, userID INTEGER, time INTEGER, action VARCHAR(80), additionalData TEXT',
        'edit_history_entry' => 'entryID INTEGER PRIMARY KEY, objectTypeID INTEGER, objectID INTEGER, userID INTEGER, username VARCHAR(100), time INTEGER, obsoletedAt INTEGER, message TEXT',
        'moderation_queue' => 'queueID INTEGER PRIMARY KEY, objectTypeID INTEGER, objectID INTEGER, userID INTEGER, time INTEGER, status INTEGER, additionalData TEXT',
        'smiley' => 'smileyID INTEGER PRIMARY KEY, smileyPath VARCHAR(255), smileyTitle VARCHAR(255), smileyCode VARCHAR(191), aliases TEXT, showOrder INTEGER DEFAULT 0',
        'bbcode' => 'bbcodeID INTEGER PRIMARY KEY, bbcodeTag VARCHAR(191)',
        'conversation' => 'conversationID INTEGER PRIMARY KEY, subject VARCHAR(255), time INTEGER, userID INTEGER, username VARCHAR(255), isClosed INTEGER DEFAULT 0, isDraft INTEGER DEFAULT 0',
        'conversation_message' => "messageID INTEGER PRIMARY KEY, conversationID INTEGER, userID INTEGER, username VARCHAR(255), message TEXT, time INTEGER, enableHtml INTEGER DEFAULT 0, ipAddress VARCHAR(39) DEFAULT ''",
        'conversation_to_user' => 'conversationID INTEGER, participantID INTEGER, username VARCHAR(191), hideConversation INTEGER DEFAULT 0, isInvisible INTEGER DEFAULT 0, lastVisitTime INTEGER DEFAULT 0',
        'conversation_label' => 'labelID INTEGER PRIMARY KEY, userID INTEGER, label VARCHAR(80)',
        'conversation_label_to_object' => 'labelID INTEGER, conversationID INTEGER, PRIMARY KEY (labelID, conversationID)',
        'user_infraction_warning' => 'userWarningID INTEGER PRIMARY KEY, userID INTEGER, judgeID INTEGER, time INTEGER, expires INTEGER DEFAULT 0, title VARCHAR(255), reason TEXT, points INTEGER, revoked INTEGER DEFAULT 0',
        'user_object_watch' => 'watchID INTEGER PRIMARY KEY, objectTypeID INTEGER, objectID INTEGER, userID INTEGER, notification INTEGER DEFAULT 0',
    ];
    private const array CORE_6 = [
        'file' => 'fileID INTEGER PRIMARY KEY, filename VARCHAR(255), fileHash CHAR(64), fileExtension VARCHAR(10)',
        'reaction_type' => 'reactionTypeID INTEGER PRIMARY KEY, title VARCHAR(255), showOrder INTEGER, iconFile VARCHAR(255)',
        'page' => "pageID INTEGER PRIMARY KEY, identifier VARCHAR(191), name VARCHAR(255), pageType VARCHAR(20), isDisabled INTEGER DEFAULT 0, originIsSystem INTEGER DEFAULT 0, permissions TEXT",
        'page_content' => "pageContentID INTEGER PRIMARY KEY, pageID INTEGER, languageID INTEGER, title VARCHAR(255), content TEXT, customURL VARCHAR(255) DEFAULT ''",
        'acl_simple_to_group' => 'objectTypeID INTEGER, objectID INTEGER, groupID INTEGER, PRIMARY KEY (objectTypeID, objectID, groupID)',
        'article' => 'articleID INTEGER PRIMARY KEY',
        'notice' => 'noticeID INTEGER PRIMARY KEY',
    ];
    private const array FORUM = [
        'board' => "boardID INTEGER PRIMARY KEY, parentID INTEGER, position INTEGER, boardType INTEGER DEFAULT 0, title VARCHAR(255), description TEXT, descriptionUseHtml INTEGER DEFAULT 0, externalURL VARCHAR(255) DEFAULT '', countUserPosts INTEGER DEFAULT 1, isClosed INTEGER DEFAULT 0, isInvisible INTEGER DEFAULT 0, sortField VARCHAR(20) DEFAULT ''",
        'thread' => 'threadID INTEGER PRIMARY KEY, boardID INTEGER, topic VARCHAR(255), time INTEGER, userID INTEGER, username VARCHAR(255), views INTEGER DEFAULT 0, isAnnouncement INTEGER DEFAULT 0, isSticky INTEGER DEFAULT 0, isDisabled INTEGER DEFAULT 0, isClosed INTEGER DEFAULT 0, isDeleted INTEGER DEFAULT 0, movedThreadID INTEGER, isDone INTEGER DEFAULT 0, deleteTime INTEGER DEFAULT 0',
        'thread_announcement' => 'boardID INTEGER, threadID INTEGER, PRIMARY KEY (boardID, threadID)',
        'post' => "postID INTEGER PRIMARY KEY, threadID INTEGER, userID INTEGER, username VARCHAR(255), subject VARCHAR(255) DEFAULT '', message TEXT, time INTEGER, isDeleted INTEGER DEFAULT 0, isDisabled INTEGER DEFAULT 0, editorID INTEGER, lastEditTime INTEGER DEFAULT 0, editCount INTEGER DEFAULT 0, enableHtml INTEGER DEFAULT 0, ipAddress VARCHAR(39) DEFAULT '', deleteTime INTEGER DEFAULT 0",
    ];
    private const array FORUM_6 = [
        'thread_form_option' => 'optionID INTEGER PRIMARY KEY, optionTitle VARCHAR(255), showOrder INTEGER DEFAULT 0',
        'thread_form_option_value' => 'postID INTEGER, optionID INTEGER, optionValue TEXT, PRIMARY KEY (postID, optionID)',
        'thread_user_status' => 'userID INTEGER, threadID INTEGER, status VARCHAR(20), PRIMARY KEY (userID, threadID)',
        'board_user_status' => 'userID INTEGER, boardID INTEGER, status VARCHAR(20), PRIMARY KEY (userID, boardID)',
    ];

    private const array CORE_3 = [
        'package' => 'packageID INTEGER PRIMARY KEY, package VARCHAR(255), packageVersion VARCHAR(255)',
        'option' => 'optionID INTEGER PRIMARY KEY, optionName VARCHAR(191), optionValue TEXT',
        'language' => 'languageID INTEGER PRIMARY KEY, languageCode VARCHAR(20), isDefault INTEGER DEFAULT 0',
        'language_item' => 'languageItemID INTEGER PRIMARY KEY, languageID INTEGER, languageItem VARCHAR(191), languageItemValue TEXT, languageCustomItemValue TEXT, languageUseCustomValue INTEGER DEFAULT 0',
        'group' => 'groupID INTEGER PRIMARY KEY, groupName VARCHAR(255), groupDescription TEXT, groupType INTEGER, userOnlineMarking VARCHAR(255)',
        'group_option' => 'optionID INTEGER PRIMARY KEY, optionName VARCHAR(191)',
        'group_option_value' => 'groupID INTEGER, optionID INTEGER, optionValue TEXT, PRIMARY KEY (groupID, optionID)',
        'group_leader' => 'groupID INTEGER, leaderUserID INTEGER, leaderGroupID INTEGER DEFAULT 0, PRIMARY KEY (groupID, leaderUserID, leaderGroupID)',
        'user_to_groups' => 'userID INTEGER, groupID INTEGER, PRIMARY KEY (userID, groupID)',
        'user' => "userID INTEGER PRIMARY KEY, username VARCHAR(255), email VARCHAR(255), password VARCHAR(40) DEFAULT '', salt VARCHAR(40) DEFAULT '', languageID INTEGER DEFAULT 0, registrationDate INTEGER, banned INTEGER DEFAULT 0, banReason TEXT, activationCode INTEGER DEFAULT 0, avatarID INTEGER DEFAULT 0, disableAvatar INTEGER DEFAULT 0, signature TEXT, enableSignatureSmilies INTEGER DEFAULT 1, enableSignatureHtml INTEGER DEFAULT 0, enableSignatureBBCodes INTEGER DEFAULT 1, disableSignature INTEGER DEFAULT 0, lastActivityTime INTEGER DEFAULT 0, userTitle VARCHAR(255) DEFAULT ''",
        'avatar' => 'avatarID INTEGER PRIMARY KEY, avatarExtension VARCHAR(7), userID INTEGER',
        'user_option' => 'optionID INTEGER PRIMARY KEY, optionName VARCHAR(191), categoryName VARCHAR(191), optionType VARCHAR(255), selectOptions TEXT, required INTEGER DEFAULT 0, visible INTEGER DEFAULT 0, showOrder INTEGER DEFAULT 0, disabled INTEGER DEFAULT 0',
        'user_option_category' => 'categoryID INTEGER PRIMARY KEY, categoryName VARCHAR(191), parentCategoryName VARCHAR(191)',
        'user_blacklist' => 'userID INTEGER, blackUserID INTEGER, time INTEGER, PRIMARY KEY (userID, blackUserID)',
        'user_whitelist' => 'userID INTEGER, whiteUserID INTEGER, PRIMARY KEY (userID, whiteUserID)',
        'user_guestbook' => 'entryID INTEGER PRIMARY KEY, ownerID INTEGER, userID INTEGER, username VARCHAR(255), message TEXT, time INTEGER, enableSmilies INTEGER DEFAULT 1, enableHtml INTEGER DEFAULT 0, enableBBCodes INTEGER DEFAULT 1, commentTime INTEGER DEFAULT 0',
        'attachment' => 'attachmentID INTEGER PRIMARY KEY, containerID INTEGER, containerType VARCHAR(80), userID INTEGER, attachmentName VARCHAR(255), downloads INTEGER DEFAULT 0, uploadTime INTEGER DEFAULT 0',
        'poll' => 'pollID INTEGER PRIMARY KEY, messageID INTEGER, messageType VARCHAR(80), question VARCHAR(255), time INTEGER, endTime INTEGER DEFAULT 0, choiceCount INTEGER DEFAULT 1, votesNotChangeable INTEGER DEFAULT 0',
        'poll_option' => 'pollOptionID INTEGER PRIMARY KEY, pollID INTEGER, pollOption VARCHAR(255), showOrder INTEGER DEFAULT 0',
        'poll_option_vote' => 'pollID INTEGER, pollOptionID INTEGER, userID INTEGER, ipAddress VARCHAR(15)',
        'tag' => 'tagID INTEGER PRIMARY KEY, name VARCHAR(191)',
        'tag_taggable' => 'taggableID INTEGER PRIMARY KEY, name VARCHAR(191), packageID INTEGER',
        'tag_to_object' => 'objectID INTEGER, tagID INTEGER, taggableID INTEGER, PRIMARY KEY (taggableID, objectID, tagID)',
        'smiley' => 'smileyID INTEGER PRIMARY KEY, smileyPath VARCHAR(255), smileyTitle VARCHAR(255), smileyCode VARCHAR(191), showOrder INTEGER DEFAULT 0',
        'pm' => 'pmID INTEGER PRIMARY KEY, parentPmID INTEGER DEFAULT 0, userID INTEGER, username VARCHAR(255), subject VARCHAR(255), message TEXT, time INTEGER, isDraft INTEGER DEFAULT 0, saveInOutbox INTEGER DEFAULT 1, enableSmilies INTEGER DEFAULT 1, enableHtml INTEGER DEFAULT 0, enableBBCodes INTEGER DEFAULT 1',
        'pm_to_user' => 'pmID INTEGER, recipientID INTEGER, recipient VARCHAR(191), folderID INTEGER DEFAULT 0, isDeleted INTEGER DEFAULT 0, isBlindCopy INTEGER DEFAULT 0, isViewed INTEGER DEFAULT 0, PRIMARY KEY (pmID, recipientID)',
        'pm_folder' => 'folderID INTEGER PRIMARY KEY, userID INTEGER, folderName VARCHAR(255)',
    ];
    private const array FORUM_3 = [
        'board' => "boardID INTEGER PRIMARY KEY, parentID INTEGER DEFAULT 0, title VARCHAR(255), description TEXT, allowDescriptionHtml INTEGER DEFAULT 0, boardType INTEGER DEFAULT 0, externalURL VARCHAR(255) DEFAULT '', prefixes TEXT, prefixMode INTEGER DEFAULT 0, sortField VARCHAR(20) DEFAULT '', isClosed INTEGER DEFAULT 0, countUserPosts INTEGER DEFAULT 1, isInvisible INTEGER DEFAULT 0",
        'board_structure' => 'parentID INTEGER, boardID INTEGER, position INTEGER, PRIMARY KEY (parentID, boardID)',
        'board_to_group' => 'boardID INTEGER, groupID INTEGER, canViewBoard INTEGER DEFAULT -1, canEnterBoard INTEGER DEFAULT -1, canReadThread INTEGER DEFAULT -1, canReadOwnThread INTEGER DEFAULT -1, canStartThread INTEGER DEFAULT -1, canReplyThread INTEGER DEFAULT -1, canReplyOwnThread INTEGER DEFAULT -1, canStartThreadWithoutModeration INTEGER DEFAULT -1, canReplyThreadWithoutModeration INTEGER DEFAULT -1, PRIMARY KEY (boardID, groupID)',
        'board_to_user' => 'boardID INTEGER, userID INTEGER, canViewBoard INTEGER DEFAULT -1, PRIMARY KEY (boardID, userID)',
        'board_moderator' => 'boardID INTEGER, userID INTEGER DEFAULT 0, groupID INTEGER DEFAULT 0, PRIMARY KEY (boardID, userID, groupID)',
        'thread' => "threadID INTEGER PRIMARY KEY, boardID INTEGER, prefix VARCHAR(255) DEFAULT '', topic VARCHAR(255), time INTEGER, userID INTEGER, username VARCHAR(255), views INTEGER DEFAULT 0, isAnnouncement INTEGER DEFAULT 0, isSticky INTEGER DEFAULT 0, isDisabled INTEGER DEFAULT 0, isClosed INTEGER DEFAULT 0, isDeleted INTEGER DEFAULT 0, movedThreadID INTEGER DEFAULT 0, isDone INTEGER DEFAULT 0, deleteTime INTEGER DEFAULT 0, deletedByID INTEGER DEFAULT 0, deleteReason TEXT",
        'thread_announcement' => 'boardID INTEGER, threadID INTEGER, PRIMARY KEY (boardID, threadID)',
        'thread_subscription' => 'userID INTEGER, threadID INTEGER, enableNotification INTEGER DEFAULT 0, PRIMARY KEY (userID, threadID)',
        'board_subscription' => 'userID INTEGER, boardID INTEGER, enableNotification INTEGER DEFAULT 0, PRIMARY KEY (userID, boardID)',
        'thread_rating' => 'threadID INTEGER, rating INTEGER, userID INTEGER',
        'post' => "postID INTEGER PRIMARY KEY, threadID INTEGER, userID INTEGER, username VARCHAR(255), subject VARCHAR(255) DEFAULT '', message TEXT, time INTEGER, isDeleted INTEGER DEFAULT 0, isDisabled INTEGER DEFAULT 0, editorID INTEGER DEFAULT 0, lastEditTime INTEGER DEFAULT 0, editCount INTEGER DEFAULT 0, enableSmilies INTEGER DEFAULT 1, enableHtml INTEGER DEFAULT 0, enableBBCodes INTEGER DEFAULT 1, ipAddress VARCHAR(39) DEFAULT '', deleteTime INTEGER DEFAULT 0, deletedByID INTEGER DEFAULT 0, deleteReason TEXT",
    ];

    private const array TABLES_2 = [
        'options' => 'optionid INTEGER PRIMARY KEY, varname VARCHAR(100), value TEXT',
        'languages' => 'itemid INTEGER PRIMARY KEY, languagepackid INTEGER, itemname VARCHAR(100), item TEXT',
        'groups' => 'groupid INTEGER PRIMARY KEY, title VARCHAR(100), grouptype INTEGER, useronlinemarking VARCHAR(255), description TEXT',
        'groupvariables' => 'variableid INTEGER PRIMARY KEY, variablename VARCHAR(100)',
        'groupvalues' => 'groupid INTEGER, variableid INTEGER, value TEXT, PRIMARY KEY (groupid, variableid)',
        'groupleaders' => 'groupid INTEGER, userid INTEGER, PRIMARY KEY (groupid, userid)',
        'users' => "userid INTEGER PRIMARY KEY, username VARCHAR(100), password VARCHAR(50) DEFAULT '', sha1_password VARCHAR(40) DEFAULT '', email VARCHAR(150), title VARCHAR(100) DEFAULT '', regdate INTEGER, lastvisit INTEGER DEFAULT 0, lastactivity INTEGER DEFAULT 0, homepage VARCHAR(255) DEFAULT '', birthday VARCHAR(10) DEFAULT '0000-00-00', avatarid INTEGER DEFAULT 0, gender INTEGER DEFAULT 0, invisible INTEGER DEFAULT 0, timezoneoffset VARCHAR(4) DEFAULT '', activation INTEGER DEFAULT 1, blocked INTEGER DEFAULT 0, signature TEXT, allowsightml INTEGER DEFAULT 0, disablesignature INTEGER DEFAULT 0",
        'user2groups' => 'userid INTEGER, groupid INTEGER, PRIMARY KEY (userid, groupid)',
        'userfields' => 'userid INTEGER PRIMARY KEY, field1 TEXT, field2 TEXT, field3 TEXT, field20 TEXT, field22 TEXT',
        'profilefields' => 'profilefieldid INTEGER PRIMARY KEY, title VARCHAR(100), description TEXT, required INTEGER DEFAULT 0, hidden INTEGER DEFAULT 0, fieldorder INTEGER, fieldtype VARCHAR(20), fieldoptions TEXT',
        'avatars' => 'avatarid INTEGER PRIMARY KEY, avatarextension VARCHAR(7), userid INTEGER',
        'smilies' => 'smilieid INTEGER PRIMARY KEY, smiliepath VARCHAR(250), smilietitle VARCHAR(250), smiliecode VARCHAR(250), smilieorder INTEGER DEFAULT 0',
        'bbcodes' => 'bbcodeid INTEGER PRIMARY KEY, bbcodetag VARCHAR(250)',
        'ranks' => 'rankid INTEGER PRIMARY KEY, groupid INTEGER, needposts INTEGER, gender INTEGER DEFAULT 0, ranktitle VARCHAR(70)',
        'boards' => "boardid INTEGER PRIMARY KEY, boardorder INTEGER, parentid INTEGER, title VARCHAR(70), password VARCHAR(25) DEFAULT '', description TEXT, isboard INTEGER DEFAULT 1, externalurl VARCHAR(255) DEFAULT '', closed INTEGER DEFAULT 0, invisible INTEGER DEFAULT 0, countuserposts INTEGER DEFAULT 1, prefix TEXT, prefixuse INTEGER DEFAULT 0",
        'permissions' => 'boardid INTEGER, groupid INTEGER, can_view_board INTEGER DEFAULT -1, can_enter_board INTEGER DEFAULT -1, can_read_thread INTEGER DEFAULT -1, can_start_topic INTEGER DEFAULT -1, can_reply_topic INTEGER DEFAULT -1, can_reply_own_topic INTEGER DEFAULT -1, can_post_without_moderation INTEGER DEFAULT -1, PRIMARY KEY (boardid, groupid)',
        'moderators' => 'userid INTEGER, boardid INTEGER, PRIMARY KEY (userid, boardid)',
        'access' => 'userid INTEGER, boardid INTEGER, PRIMARY KEY (userid, boardid)',
        'threads' => "threadid INTEGER PRIMARY KEY, boardid INTEGER, prefix VARCHAR(250) DEFAULT '', topic VARCHAR(250), starttime INTEGER, starterid INTEGER, starter VARCHAR(50), views INTEGER DEFAULT 0, closed INTEGER DEFAULT 0, pollid INTEGER DEFAULT 0, important INTEGER DEFAULT 0, visible INTEGER DEFAULT 1",
        'announcements' => 'boardid INTEGER, threadid INTEGER, PRIMARY KEY (boardid, threadid)',
        'posts' => "postid INTEGER PRIMARY KEY, threadid INTEGER, userid INTEGER, username VARCHAR(50), posttopic VARCHAR(250) DEFAULT '', posttime INTEGER, message TEXT, edittime INTEGER DEFAULT 0, editorid INTEGER DEFAULT 0, editcount INTEGER DEFAULT 0, allowsmilies INTEGER DEFAULT 1, allowhtml INTEGER DEFAULT 0, allowbbcode INTEGER DEFAULT 1, ipaddress VARCHAR(15) DEFAULT '', visible INTEGER DEFAULT 1",
        'polls' => 'pollid INTEGER PRIMARY KEY, threadid INTEGER, question VARCHAR(100), starttime INTEGER, choicecount INTEGER DEFAULT 1, timeout INTEGER DEFAULT 0',
        'polloptions' => 'polloptionid INTEGER PRIMARY KEY, pollid INTEGER, polloption VARCHAR(250), votes INTEGER DEFAULT 0',
        'attachments' => 'attachmentid INTEGER PRIMARY KEY, postid INTEGER DEFAULT 0, privatemessageid INTEGER DEFAULT 0, attachmentname VARCHAR(250), attachmentextension VARCHAR(7), userid INTEGER, uploadtime INTEGER, counter INTEGER DEFAULT 0',
        'privatemessage' => 'privatemessageid INTEGER PRIMARY KEY, senderid INTEGER, subject VARCHAR(250), message TEXT, sendtime INTEGER, allowsmilies INTEGER DEFAULT 1, allowhtml INTEGER DEFAULT 0, allowbbcode INTEGER DEFAULT 1',
        'privatemessagereceipts' => 'privatemessageid INTEGER, recipientid INTEGER, folderid INTEGER DEFAULT 0, blindcopy INTEGER DEFAULT 0, deletepm INTEGER DEFAULT 0, view INTEGER DEFAULT 0, PRIMARY KEY (privatemessageid, recipientid)',
        'folders' => 'folderid INTEGER PRIMARY KEY, userid INTEGER, title VARCHAR(100)',
        'subscribethreads' => 'userid INTEGER, threadid INTEGER, emailnotify INTEGER DEFAULT 0, PRIMARY KEY (userid, threadid)',
        'subscribeboards' => 'userid INTEGER, boardid INTEGER, emailnotify INTEGER DEFAULT 0, PRIMARY KEY (userid, boardid)',
        'events' => 'eventid INTEGER PRIMARY KEY',
    ];

    /** Groups: title, description, kind, color, and what else they may. */
    private const array GROUPS = [
        1 => ['Everyone', '', 1], 2 => ['Guests', '', 2], 3 => ['Registered users', '', 3], 4 => ['Administrators', '', 4], 5 => ['Harbour masters', '', 4], 6 => ['Sailors', 'Everybody with a boat', 5], 7 => ['Crew', '', 6], 8 => ['Old hands', '', 7],
        9 => ['Newcomers', '', 4], 10 => ['Helpers', '', 4],
    ];

    /** Who is in which of them, beside those for all. */
    private const array PEOPLE = [
        1 => ['Ada', [4]], 2 => ['Bram', [5]], 3 => ['Cleo', [6, 7, 8]], 4 => ['Dara', [6]], 5 => ['Emil', []], 6 => ['Finn', []], 7 => ['Gwen', [9]], 8 => ['Hugo', [10]], 9 => ['Ida', []],
    ];

    /** Forums: the one they are in, title and description. */
    private const array FORUMS = [
        1 => [0, 'Harbour', ''], 2 => [1, 'Boats & more', 'Buy, sell & swap'], 3 => [1, "Crew's cabin", ''], 4 => [1, 'News', ''], 5 => [1, 'Chandlery', ''], 6 => [1, 'Applications', ''], 7 => [0, 'Attic', ''], 8 => [0, 'Logbook', ''],
        9 => [1, 'Questions', ''], 10 => [2, 'Workshop', ''], 11 => [3, 'Bunks', ''],
    ];

    /** What forums say of groups: view and enter, read, own threads, start, reply, reply to own threads, start and reply freely. */
    private const array SAID = [
        3 => [1 => ['view' => false, 'read' => false], 5 => ['view' => true, 'read' => true], 7 => ['view' => true, 'read' => true]],
        4 => [3 => ['start' => false, 'checked' => false], 4 => ['start' => true], 5 => ['start' => true, 'checked' => true]],
        2 => [9 => ['start' => false]],
        10 => [3 => ['freely' => false]],
    ];

    private int $phrases = 0;

    /**
     * @param 2|3|4|6 $version
     */
    private function __construct(public readonly string $directory, public readonly int $version)
    {
    }

    /**
     * @param 2|3|4|6 $version
     */
    public static function create(int $version = 6): self
    {
        $fixture = new self(sys_get_temp_dir() . '/inferno-woltlab-' . bin2hex(random_bytes(6)), $version);
        mkdir("{$fixture->directory}/target", 0o777, true);
        // In version 3 the files are in a directory of their own, beside the forum's.
        $root = "{$fixture->directory}/board" . ($version === 3 ? '/wcf' : '');
        foreach ([...$fixture->files(), 'images/smilies/anchor.png' => 'png'] as $place => $file) {
            is_dir(dirname("{$root}/{$place}")) || mkdir(dirname("{$root}/{$place}"), 0o777, true);
            file_put_contents("{$root}/{$place}", $file === 'png' ? self::picture() : $file);
        }
        $fixture->write($fixture->connection());
        return $fixture;
    }

    private static function picture(): string
    {
        ob_start();
        imagepng(imagecreatetruecolor(64, 64));
        return (string) ob_get_clean();
    }

    /**
     * The files of its members, where the version keeps them: two of a post, one of a message, and two avatars.
     *
     * @return array<string, string> place => what is in it, or "png"
     */
    private function files(): array
    {
        $files = ['png', 'Two of ash', 'Slack water at 9:10', 'png', 'png'];
        $places = match ($this->version) {
            6 => array_map(fn (int $file): string => '_data/' . (in_array($file, [12, 13], true) ? 'private' : 'public') . '/files/' . substr(self::hash($file), 0, 2) . '/' . substr(self::hash($file), 2, 2) . "/{$file}-" . self::hash($file) . (in_array($file, [12, 13], true) ? '.bin' : '.png'), [11, 12, 13, 14]),
            4 => array_map(static fn (int $file): string => 'attachments/' . substr(self::hash($file, 'sha1'), 0, 2) . "/{$file}-" . self::hash($file, 'sha1') . ($file === 2 ? '.bin' : ''), [1, 2, 3]),
            3 => ['attachments/attachment-1', 'attachments/attachment-2', 'attachments/attachment-3', 'images/avatars/avatar-1.png'],
            2 => ['attachments/0/attachment-1.png', 'attachments/attachment-2.txt', 'attachments/attachment-3.txt', 'images/avatars/avatar-1.png'],
        };
        if ($this->version > 3) {
            $places[] = 'images/avatars/' . substr(self::hash(2, 'sha1'), 0, 2) . '/2-' . self::hash(2, 'sha1') . '.png';
        }
        if ($this->version === 4) {
            array_splice($places, 3, 0, ['images/avatars/' . substr(self::hash(1, 'sha1'), 0, 2) . '/1-' . self::hash(1, 'sha1') . '.png']);
        }
        return array_combine($places, array_slice($files, 0, count($places)));
    }

    private static function hash(int $file, string $way = 'sha256'): string
    {
        return hash($way, "file {$file}");
    }

    /** What the importer is told of the tables. */
    public function prefix(): string
    {
        return $this->version === 2 ? 'bb1_' : 'wcf1_';
    }

    /** @return array<string, string> table, with its prefix => its columns */
    private function tables(): array
    {
        $core = match ($this->version) {
            2 => self::TABLES_2,
            3 => self::CORE_3,
            4 => self::CORE,
            6 => [...self::CORE, ...self::CORE_6],
        };
        $forum = match ($this->version) {
            2 => [],
            3 => self::FORUM_3,
            4 => self::FORUM,
            6 => [...self::FORUM, ...self::FORUM_6],
        };
        if ($this->version > 2) {
            $core['user_option_value'] = 'userID INTEGER PRIMARY KEY, ' . implode(', ', array_map(static fn (int $option): string => "userOption{$option} TEXT", array_keys($this->options())));
        }
        $has = static function (array &$tables, string $table, string $columns): void {
            $tables[$table] .= ", {$columns}";
        };
        if ($this->version === 4) {
            $has($core, 'user', 'signatureEnableBBCodes INTEGER DEFAULT 1, signatureEnableSmilies INTEGER DEFAULT 1');
            $has($core, 'conversation_message', 'enableBBCodes INTEGER DEFAULT 1, enableSmilies INTEGER DEFAULT 1');
            $has($forum, 'post', 'enableBBCodes INTEGER DEFAULT 1, enableSmilies INTEGER DEFAULT 1');
            $has($forum, 'thread', 'enableTime INTEGER DEFAULT 0');
            unset($core['bbcode']);
        } elseif ($this->version === 6) {
            $has($core, 'user', 'emailConfirmed CHAR(40), avatarFileID INTEGER');
            $has($core, 'attachment', 'fileID INTEGER');
            $has($core, 'like', 'reactionTypeID INTEGER');
            $has($core, 'comment', 'enableHtml INTEGER DEFAULT 0, isDisabled INTEGER DEFAULT 0');
            $has($core, 'conversation_to_user', 'joinedAt INTEGER DEFAULT 0, leftAt INTEGER DEFAULT 0');
            $has($forum, 'board', 'isPrivate INTEGER DEFAULT 0, enableBestAnswer INTEGER DEFAULT 0');
            $has($forum, 'thread', 'bestAnswerPostID INTEGER, enableTime INTEGER DEFAULT 0');
        }
        $tables = [];
        foreach ([[$core, $this->prefix()], [$forum, $this->version === 3 ? 'wbb1_1_' : 'wbb1_']] as [$of, $prefix]) {
            foreach ($of as $table => $columns) {
                $tables[$prefix . $table] = $columns;
            }
        }
        return $tables;
    }

    /** The tables, in SQLite or MariaDB. */
    public function write(Connection $db): void
    {
        foreach ($this->tables() as $table => $columns) {
            $db->execute("CREATE TABLE {$table} ({$columns})");
        }
        $this->phrases = 0;
        $add = static function (string $table, array ...$rows) use ($db): void {
            foreach ($rows as $row) {
                $db->insert($table, $row, idColumn: null);
            }
        };
        if ($this->version === 2) {
            $this->writeVersion2(static fn (string $table, array ...$rows) => $add("bb1_{$table}", ...$rows));
            return;
        }
        $core = static fn (string $table, array ...$rows) => $add("wcf1_{$table}", ...$rows);
        $forum = fn (string $table, array ...$rows) => $add(($this->version === 3 ? 'wbb1_1_' : 'wbb1_') . $table, ...$rows);
        $this->settings($core);
        $this->groups($core);
        $this->people($core);
        $this->profiles($core);
        $this->forums($core, $forum);
        $this->threads($core, $forum);
        $this->posts($core, $forum);
        $this->version === 3 ? $this->restOf3($core, $forum) : $this->rest($core, $forum);
    }

    /** Removes the forum's tables from a database it shares. */
    public function drop(Connection $db): void
    {
        foreach (array_keys($this->tables()) as $table) {
            $db->execute("DROP TABLE IF EXISTS {$table}");
        }
    }

    public function databasePath(): string
    {
        return $this->directory . '/woltlab.sqlite';
    }

    public function connection(): Connection
    {
        return Connection::fromConfig(['driver' => 'sqlite', 'database' => $this->databasePath()]);
    }

    public function remove(): void
    {
        if (!str_starts_with($this->directory, sys_get_temp_dir() . '/inferno-woltlab-') || !is_dir($this->directory)) {
            return;
        }
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->directory, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($files as $file) {
            $file->isDir() && !$file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->directory);
    }

    /** A text as the version keeps it: what its editor writes since WoltLab Suite, or BBCode. */
    private function text(string $html, string $codes): string
    {
        return $this->version === 6 ? $html : $codes;
    }

    private static function code(string $name, mixed ...$attributes): string
    {
        return '<woltlab-metacode data-name="' . $name . '" data-attributes="' . base64_encode((string) json_encode($attributes)) . '"></woltlab-metacode>';
    }

    /** @param Closure(string, array<string, mixed>...): void $core */
    private function phrase(Closure $core, string $name, string $text, ?string $changed = null, int $language = 1): void
    {
        $core('language_item', ['languageItemID' => ++$this->phrases, 'languageID' => $language, 'languageItem' => $name, 'languageItemValue' => $text] + ($changed !== null ? ['languageCustomItemValue' => $changed, 'languageUseCustomValue' => 1] : []));
    }

    /** @param Closure(string, array<string, mixed>...): void $core */
    private function settings(Closure $core): void
    {
        $core('package', ['packageID' => 1, 'package' => 'com.woltlab.wcf', 'packageVersion' => [3 => '1.1.10', 4 => '2.1.24', 6 => '6.2.10'][$this->version] ?? '']);
        $core('package', ['packageID' => 2, 'package' => 'com.woltlab.wbb', 'packageVersion' => [3 => '3.1.8', 4 => '4.1.24', 6 => '6.2.3'][$this->version] ?? '']);
        $number = 0;
        foreach (['page_url' => 'https://old.example/forum', 'register_forbidden_usernames' => "boss*\nskipper", 'register_forbidden_emails' => "*@spam.example\ntroll@bad.example", 'profile_show_old_username' => '1500', 'register_activation_method' => '1', 'thread_default_prefixes' => "[Swap]\n[Free]"] as $name => $value) {
            $core('option', ['optionID' => ++$number, 'optionName' => $name, 'optionValue' => $value]);
        }
        $core('language', ['languageID' => 1, 'languageCode' => 'en', 'isDefault' => 1], ['languageID' => 2, 'languageCode' => 'de', 'isDefault' => 0]);
        $smile = $this->version === 6 ? 'images/smilies/emojione/1f642.png' : 'images/smilies/smile.png';
        $more = static fn (string $aliases): array => ['aliases' => $aliases];
        $core('smiley', ['smileyID' => 1, 'smileyPath' => $smile, 'smileyTitle' => 'wcf.smiley.smile', 'smileyCode' => ':)', 'showOrder' => 1] + ($this->version > 3 ? $more(':-)') : []));
        $core('smiley', ['smileyID' => 2, 'smileyPath' => 'images/smilies/anchor.png', 'smileyTitle' => 'Anchor', 'smileyCode' => ':anchor:', 'showOrder' => 2] + ($this->version > 3 ? $more('') : []));
        if ($this->version > 3) {
            $core('application', ['packageID' => 2, 'domainName' => 'old.example', 'domainPath' => '/forum/']);
            $definitions = array_values(array_unique(array_column(self::TYPES, 0)));
            foreach ($definitions as $id => $name) {
                $core('object_type_definition', ['definitionID' => $id + 1, 'definitionName' => "com.woltlab.wcf.{$name}"]);
            }
            foreach (self::TYPES as $id => [$definition, $type]) {
                $core('object_type', ['objectTypeID' => $id, 'definitionID' => (int) array_search($definition, $definitions, true) + 1, 'objectType' => $type]);
            }
        }
        if ($this->version === 6) {
            $core('bbcode', ['bbcodeID' => 1, 'bbcodeTag' => 'b'], ['bbcodeID' => 2, 'bbcodeTag' => 'glow']);
        }
    }

    /** @param Closure(string, array<string, mixed>...): void $core */
    private function groups(Closure $core): void
    {
        [$group, $option, $value] = $this->version === 3 ? ['group', 'group_option', 'group_option_value'] : ['user_group', 'user_group_option', 'user_group_option_value'];
        $board = ['canViewBoard', 'canEnterBoard', 'canReadThread', 'canReadOwnThread', 'canStartThread', 'canReplyThread', 'canReplyOwnThread', 'canStartThreadWithoutModeration', 'canReplyThreadWithoutModeration'];
        $moderates = ['canEditPost', 'canDeletePost', 'canDeleteThread', 'canCloseThread', 'canPinThread', 'canMoveThread', 'canEnablePost', 'canEnableThread', 'canReadDeletedPost', 'canReadDeletedThread', 'canReadPrivateThread'];
        $options = [...array_map(static fn (string $right): string => "user.board.{$right}", $board), ...array_map(static fn (string $right): string => "mod.board.{$right}", $moderates), 'admin.general.canUseAcp', 'admin.user.accessibleGroups', $this->version === 3 ? 'user.profile.canView' : 'user.profile.canViewUserProfile'];
        foreach ($options as $id => $name) {
            $core($option, ['optionID' => $id + 1, 'optionName' => $name]);
        }
        $all = implode(',', array_diff(array_keys(self::GROUPS), $this->version === 6 ? [4] : []));
        foreach (self::GROUPS as $id => [$title, $description, $kind]) {
            // Groups that come with it have names that can be translated.
            if ($id < 5) {
                $this->phrase($core, "wcf.acp.group.group{$id}", $title);
            }
            $core($group, [
                'groupID' => $id, 'groupName' => $id < 5 ? "wcf.acp.group.group{$id}" : $title, 'groupDescription' => $description, 'groupType' => $id === 4 && $this->version === 6 ? 9 : $kind,
                'userOnlineMarking' => $id === 6 ? '<span style="font-weight: bold; color: #cc0000">%s</span>' : '%s',
            ]);
            $has = match ($id) {
                1 => ['user.board.canViewBoard' => 1, 'user.board.canEnterBoard' => 1, 'user.board.canReadThread' => 1, end($options) => 1],
                3 => array_fill_keys(array_map(static fn (string $right): string => "user.board.{$right}", $board), 1),
                4 => [...array_fill_keys($options, 1), 'admin.user.accessibleGroups' => $all],
                5 => array_fill_keys(array_map(static fn (string $right): string => "mod.board.{$right}", $moderates), 1),
                10 => ['mod.board.canEditPost' => 1, 'admin.general.canUseAcp' => 1, 'admin.user.accessibleGroups' => '6'],
                default => [],
            };
            foreach ($has as $name => $given) {
                $core($value, ['groupID' => $id, 'optionID' => (int) array_search($name, $options, true) + 1, 'optionValue' => (string) $given]);
            }
        }
        $this->version === 3 ? $core('group_leader', ['groupID' => 7, 'leaderUserID' => 3], ['groupID' => 8, 'leaderUserID' => 3]) : $core('user_group_leader', ['groupID' => 7, 'leaderID' => 3], ['groupID' => 8, 'leaderID' => 3]);
    }

    /** @param Closure(string, array<string, mixed>...): void $core */
    private function people(Closure $core): void
    {
        foreach (self::PEOPLE as $id => [$name, $groups]) {
            $core('user', [
                'userID' => $id, 'username' => $name, 'email' => "member{$id}@old.example", 'registrationDate' => self::NOW - 100_000 + $id, 'lastActivityTime' => self::NOW - 100 * $id, 'languageID' => $id === 4 ? 2 : 1,
                'userTitle' => $id === 3 ? 'Sailor & cook' : '',
                'signature' => $id === 3 ? $this->text('<p>See <strong>you</strong> <img src="https://old.example/forum/images/smilies/anchor.png" class="smiley" alt=":anchor:"></p>', 'See [b]you[/b] :anchor:') : '',
                // Finn never confirmed his address, Ida's ban is over.
                'activationCode' => $id === 6 ? 12345 : 0, 'banned' => $id === 5 || ($id === 9 && $this->version > 3) ? 1 : 0, 'banReason' => $id === 5 ? 'Shouting & worse' : '',
                ...match (true) {
                    !in_array($id, [3, 4], true) => [],
                    $this->version === 3 => ['password' => self::salted("salt{$id}"), 'salt' => "salt{$id}"],
                    $id === 4 => ['password' => 'wcf1:' . self::salted('salt4') . ':salt4'],
                    $this->version === 4 => ['password' => crypt(crypt(self::PASSWORD, '$2a$04$abcdefghijklmnopqrstuu'), '$2a$04$abcdefghijklmnopqrstuu')],
                    default => ['password' => 'Bcrypt:' . password_hash(self::PASSWORD, PASSWORD_BCRYPT, ['cost' => 4])],
                },
                ...match ($this->version) {
                    3 => ['avatarID' => in_array($id, [3, 8], true) ? 1 : 0, 'disableAvatar' => $id === 8 ? 1 : 0],
                    default => [
                        'banExpires' => [5 => self::NOW + 86_400 * 1200, 9 => self::NOW][$id] ?? 0, 'authData' => [3 => 'github:4711', 4 => 'facebook:12'][$id] ?? '', 'signatureEnableHtml' => $this->version === 6 ? 1 : 0,
                        // Cleo had another name not long ago, Emil long ago.
                        'oldUsername' => [3 => 'Cleopatra', 5 => 'Emilio'][$id] ?? '', 'lastUsernameChange' => [3 => self::NOW - 5000, 5 => self::NOW - 86_400 * 900][$id] ?? 0,
                        ...$this->version === 6 ? ['avatarFileID' => $id === 3 ? 14 : null, 'avatarID' => $id === 4 ? 2 : null, 'emailConfirmed' => $id === 6 ? str_repeat('a', 40) : null] : ['avatarID' => [3 => 1, 4 => 2][$id] ?? null],
                    ],
                },
            ]);
            foreach ([1, $id === 6 ? 2 : 3, ...$groups] as $group) {
                $core($this->version === 3 ? 'user_to_groups' : 'user_to_group', ['userID' => $id, 'groupID' => $group]);
            }
        }
        match ($this->version) {
            3 => $core('avatar', ['avatarID' => 1, 'avatarExtension' => 'png', 'userID' => 3]),
            4 => $core('user_avatar', ['avatarID' => 1, 'avatarExtension' => 'png', 'userID' => 3, 'fileHash' => self::hash(1, 'sha1')], ['avatarID' => 2, 'avatarExtension' => 'png', 'userID' => 4, 'fileHash' => self::hash(2, 'sha1')]),
            default => $core('user_avatar', ['avatarID' => 2, 'avatarExtension' => 'png', 'userID' => 4, 'fileHash' => self::hash(2, 'sha1')]),
        };
        if ($this->version === 6) {
            foreach ([11 => 'dinghy.png', 12 => 'oars.txt', 13 => 'tides.txt', 14 => 'cleo.png'] as $id => $name) {
                $core('file', ['fileID' => $id, 'filename' => $name, 'fileHash' => self::hash($id), 'fileExtension' => str_ends_with($name, 'png') ? 'png' : 'bin']);
            }
        }
    }

    /** How versions 3 and, for members from then, 4 made passwords unreadable. */
    private static function salted(string $salt): string
    {
        return sha1($salt . sha1($salt . sha1(self::PASSWORD)));
    }

    /**
     * What members say of themselves and choose: name, category, kind, choices, and who sees it.
     *
     * @return array<int, array{string, string, string, string, string}>
     */
    private function options(): array
    {
        $about = ['aboutMe', 'profile.aboutMe', $this->version === 6 ? 'aboutMe' : 'textarea', '', 'all'];
        $options = [
            1 => $about, 2 => ['birthday', 'profile.personal', 'birthday', '', 'all'], 3 => ['birthdayShowYear', 'profile.personal', 'boolean', '', 'all'],
            4 => ['gender', 'profile.personal', 'select', "0:wcf.global.noDeclaration\n1:wcf.user.gender.male\n2:wcf.user.gender.female", 'all'], 5 => ['location', 'profile.personal', 'text', '', 'all'], 6 => ['occupation', 'profile.personal', 'text', '', 'all'],
            7 => ['adminComment', 'profile.personal', 'textarea', '', 'admin'], 8 => ['homepage', 'profile.contact', 'URL', '', 'all'], 9 => ['icq', 'profile.contact', 'integer', '', 'all'], 14 => ['timezone', 'settings.general', 'select', '', 'none'],
            20 => ['option20', 'profile.personal', 'select', "s:Sail & oar\nm:Motor", 'all'], 21 => ['option21', 'profile.personal', 'text', '', 'members'], 22 => ['option22', 'profile.personal', $this->version === 3 ? 'multiselect' : 'multiSelect', "b:Bowline\nr:Reef knot\nc:Clove hitch", 'all'],
            23 => ['option23', 'profile.personal', $this->version === 6 ? 'message' : 'textarea', '', 'all'], 24 => ['option24', 'profile.personal', 'boolean', '', 'admin'], 26 => ['option26', 'profile.contact', 'text', '', 'all'],
        ];
        return $this->version === 3
            ? $options + [10 => ['invisible', 'settings.privacy', 'boolean', '', 'none'], 11 => ['acceptPm', 'settings.privacy', 'boolean', '', 'none'], 12 => ['protectedProfile', 'settings.privacy', 'boolean', '', 'none'], 13 => ['onlyBuddyCanPm', 'settings.privacy', 'boolean', '', 'none']]
            : $options + [
                10 => ['canViewProfile', 'settings.privacy', 'select', '', 'none'], 11 => ['canWriteProfileComments', 'settings.privacy', 'select', '', 'none'], 12 => ['canViewOnlineStatus', 'settings.privacy', 'select', '', 'none'],
                13 => ['canSendConversation', 'settings.privacy', 'select', '', 'none'], 25 => ['option25', 'profile.contact', $this->version === 6 ? 'labeledUrl' : 'text', '', 'all'],
            ];
    }

    /** @param Closure(string, array<string, mixed>...): void $core */
    private function profiles(Closure $core): void
    {
        foreach (['profile' => '', 'profile.aboutMe' => 'profile', 'profile.personal' => 'profile', 'profile.contact' => 'profile', 'settings' => '', 'settings.general' => 'settings', 'settings.privacy' => 'settings'] as $name => $in) {
            $core('user_option_category', ['categoryID' => ++$this->phrases, 'categoryName' => $name, 'parentCategoryName' => $in]);
        }
        foreach ($this->options() as $id => [$name, $category, $type, $choices, $audience]) {
            $core('user_option', [
                'optionID' => $id, 'optionName' => $name, 'categoryName' => $category, 'optionType' => $type, 'selectOptions' => $choices, 'required' => $id === 20 ? 1 : 0, 'showOrder' => $id, $this->version === 3 ? 'disabled' : 'isDisabled' => $id === 26 ? 1 : 0,
                'visible' => $this->version === 3 ? ['all' => 0, 'members' => 0, 'admin' => 3, 'none' => 1][$audience] : ['all' => 15, 'members' => 7, 'admin' => 2, 'none' => 0][$audience],
            ] + ($id === 25 && $this->version === 6 ? ['labeledUrl' => 'https://shop.example/%s'] : []));
        }
        foreach (['gender' => 'Gender', 'occupation' => 'Occupation', 'option20' => 'Boat &amp; oar', 'option21' => 'Home port', 'option22' => 'Knots', 'option23' => 'Motto', 'option24' => 'Licence', 'option25' => 'Shop', 'option26' => 'Telephone'] as $name => $title) {
            $this->phrase($core, "wcf.user.option.{$name}", $title);
        }
        $this->phrase($core, 'wcf.user.option.option20.description', 'What you sail');
        $this->phrase($core, 'wcf.user.gender.male', 'Male');
        $this->phrase($core, 'wcf.user.gender.female', 'Female');
        $this->phrase($core, 'wcf.user.gender.female', 'Weiblich', language: 2);
        $said = [
            3 => [1 => $this->text('<p>I <strong>sail</strong> &amp; cook.</p>', 'I [b]sail[/b] & cook.'), 2 => '1990-07-14', 3 => '1', 4 => '2', 5 => 'Pier & 7', 6 => 'Cook', 8 => 'cleo.example', 9 => '123456', 14 => $this->version === 3 ? '-5' : 'America/New_York',
                20 => 's', 21 => 'Kiel', 22 => "b\nr", 23 => $this->text('<p>Slow <em>and</em> steady</p>', 'Slow and steady'), 24 => '1', 25 => 'cleo', 26 => '0431'],
            4 => [2 => '1985-02-03', 3 => '0', 4 => '0', 5 => 'Quay 3'],
            5 => [1 => 'Hidden words', 7 => 'Pays late', 20 => 'm', 24 => '0'],
        ];
        // Dara is not seen online, and gets no mail; Emil shows his profile to few.
        $chosen = $this->version === 3 ? [4 => [10 => '1', 11 => '0'], 5 => [12 => '1']] : [4 => [11 => '2', 12 => '3', 13 => '2'], 5 => [10 => '2']];
        foreach (array_keys(self::PEOPLE) as $id) {
            $row = ['userID' => $id];
            foreach (array_intersect_key(($said[$id] ?? []) + ($chosen[$id] ?? []), $this->options()) as $option => $value) {
                $row["userOption{$option}"] = $value;
            }
            $core('user_option_value', $row);
        }
    }

    /**
     * @param Closure(string, array<string, mixed>...): void $core
     * @param Closure(string, array<string, mixed>...): void $forum
     */
    private function forums(Closure $core, Closure $forum): void
    {
        foreach (self::FORUMS as $id => [$parent, $title, $description]) {
            $isPhrase = $id === 2 && $this->version > 3;
            if ($isPhrase) {
                $this->phrase($core, 'wbb.board.board2', 'Boats', $title);
            }
            $forum('board', [
                'boardID' => $id, 'parentID' => $parent !== 0 || $this->version === 3 ? $parent : null, 'title' => $isPhrase ? 'wbb.board.board2' : $title, 'description' => $id === 2 ? 'Buy, <b>sell</b> &amp; swap' : $description,
                $this->version === 3 ? 'allowDescriptionHtml' : 'descriptionUseHtml' => $id === 2 ? 1 : 0, 'boardType' => [1 => 1, 5 => 2][$id] ?? 0, 'externalURL' => $id === 5 ? 'https://shop.example/' : '',
                'countUserPosts' => $id === 8 ? 0 : 1, 'isClosed' => $id === 8 ? 1 : 0, 'isInvisible' => $id === 7 ? 1 : 0, 'sortField' => $id === 8 ? 'topic' : '',
                ...match ($this->version) {
                    3 => ['prefixes' => $id === 2 ? "[For sale]\n[Wanted]" : '', 'prefixMode' => [2 => 2, 9 => 1][$id] ?? 0],
                    4 => ['position' => $id],
                    default => ['position' => $id, 'isPrivate' => $id === 6 ? 1 : 0, 'enableBestAnswer' => $id === 9 ? 1 : 0],
                },
            ]);
            if ($this->version === 3) {
                $forum('board_structure', ['parentID' => $parent, 'boardID' => $id, 'position' => $id]);
            }
        }
        $rights = ['view' => ['canViewBoard', 'canEnterBoard'], 'read' => ['canReadThread'], 'own' => ['canReadOwnThread'], 'start' => ['canStartThread'], 'reply' => ['canReplyThread'], 'answer' => ['canReplyOwnThread'], 'freely' => ['canStartThreadWithoutModeration'], 'checked' => ['canReplyThreadWithoutModeration']];
        $said = self::SAID;
        if ($this->version < 6) {
            // Before there were forums for it, rights did the same: everybody's own threads.
            $said[6] = [1 => ['read' => false], 3 => ['read' => false, 'own' => true, 'reply' => false, 'answer' => true], 5 => ['read' => true, 'reply' => true]];
        }
        if ($this->version === 3) {
            foreach ($said as $board => $groups) {
                foreach ($groups as $group => $says) {
                    $forum('board_to_group', ['boardID' => $board, 'groupID' => $group, ...array_merge(...array_map(static fn (string $right, bool $given): array => array_fill_keys($rights[$right], $given ? 1 : 0), array_keys($says), $says))]);
                }
            }
            $forum('board_moderator', ['boardID' => 2, 'userID' => 3, 'groupID' => 0], ['boardID' => 4, 'userID' => 0, 'groupID' => 8]);
            $forum('board_to_user', ['boardID' => 3, 'userID' => 4, 'canViewBoard' => 1]);
            return;
        }
        $options = [...array_merge(...array_values($rights)), 'canEditPost'];
        foreach ($options as $id => $name) {
            $core('acl_option', ['optionID' => $id + 1, 'objectTypeID' => 10, 'optionName' => $name]);
        }
        $number = static fn (string $name): int => (int) array_search($name, $options, true) + 1;
        foreach ($said as $board => $groups) {
            foreach ($groups as $group => $says) {
                foreach ($says as $right => $given) {
                    foreach ($rights[$right] as $name) {
                        $core('acl_option_to_group', ['optionID' => $number($name), 'objectID' => $board, 'groupID' => $group, 'optionValue' => $given ? 1 : 0]);
                    }
                }
            }
        }
        $core('acl_option_to_group', ['optionID' => $number('canEditPost'), 'objectID' => 4, 'groupID' => 8, 'optionValue' => 1]);
        $core('acl_option_to_user', ['optionID' => $number('canEditPost'), 'objectID' => 2, 'userID' => 3, 'optionValue' => 1], ['optionID' => $number('canViewBoard'), 'objectID' => 3, 'userID' => 4, 'optionValue' => 1]);
        $core('label_group', ['groupID' => 1, 'forceSelection' => 1], ['groupID' => 2, 'forceSelection' => 0]);
        $this->phrase($core, 'wcf.acp.label.label1', 'For sale');
        foreach ([1 => [1, 'wcf.acp.label.label1', 'green'], 2 => [1, 'Wanted', 'orange'], 3 => [2, 'Urgent', 'red']] as $id => [$group, $label, $color]) {
            $core('label', ['labelID' => $id, 'groupID' => $group, 'label' => $label, 'cssClassName' => $color]);
        }
        foreach ([[1, 2], [2, 2], [2, 10]] as [$group, $board]) {
            $core('label_group_to_object', ['groupID' => $group, 'objectTypeID' => 11, 'objectID' => $board]);
        }
    }

    /**
     * @param Closure(string, array<string, mixed>...): void $core
     * @param Closure(string, array<string, mixed>...): void $forum
     */
    private function threads(Closure $core, Closure $forum): void
    {
        foreach ([
            1 => [2, 3, 'A dinghy with oars', 1000, ['views' => 120, 'isSticky' => 1]], 2 => [2, 4, 'Where to moor?', 900, ['isClosed' => 1, 'isDone' => 1]], 3 => [4, 1, 'Storm warning', 800, ['isAnnouncement' => 1]], 4 => [3, 3, 'Cabin talk', 700, []],
            5 => [2, 8, 'Cheap watches', 600, ['isDeleted' => 1, 'deleteTime' => self::NOW - 590]], 6 => [2, 0, 'Is anybody there?', 500, ['isDisabled' => 1]], 7 => [4, 3, 'A dinghy with oars', 1000, ['movedThreadID' => 1]], 8 => [6, 4, 'Dara applies', 400, []],
            9 => [9, 4, 'Which rope?', 300, $this->version === 6 ? ['bestAnswerPostID' => 14] : []], 10 => [8, 2, 'An old logbook', 200, []],
        ] as $id => [$board, $by, $topic, $ago, $more]) {
            $forum('thread', [
                'threadID' => $id, 'boardID' => $board, 'topic' => $topic, 'time' => self::NOW - $ago, 'userID' => $by ?: ($this->version === 3 ? 0 : null), 'username' => self::PEOPLE[$by][0] ?? 'Passer-by', ...$more,
                ...$this->version === 3 ? ['prefix' => [1 => '[For sale]', 9 => '[Swap]', 10 => 'Old'][$id] ?? '', 'deletedByID' => $id === 5 ? 1 : 0, 'deleteReason' => $id === 5 ? 'Spam & co' : ''] : [],
            ]);
        }
        if ($this->version > 3) {
            $forum('thread', ['threadID' => 11, 'boardID' => 4, 'topic' => 'To come', 'time' => self::NOW, 'userID' => 1, 'username' => 'Ada', 'isDisabled' => 1, 'enableTime' => self::NOW + 86_400 * 1200]);
            $forum('post', ['postID' => 16, 'threadID' => 11, 'userID' => 1, 'username' => 'Ada', 'time' => self::NOW, 'message' => $this->text('<p>Regatta in <em>June</em></p>', 'Regatta in [i]June[/i]'), 'isDisabled' => 1, 'enableHtml' => $this->version === 6 ? 1 : 0]);
        }
        $forum('thread_announcement', ['boardID' => 4, 'threadID' => 3], ['boardID' => 2, 'threadID' => 3]);
        $core('tag', ['tagID' => 1, 'name' => 'boats'], ['tagID' => 2, 'name' => 'wood'], ['tagID' => 3, 'name' => 'elsewhere']);
        if ($this->version === 3) {
            $core('tag_taggable', ['taggableID' => 5, 'name' => 'com.woltlab.wbb.thread', 'packageID' => 2]);
            $core('tag_to_object', ['objectID' => 1, 'tagID' => 1, 'taggableID' => 5], ['objectID' => 1, 'tagID' => 2, 'taggableID' => 5], ['objectID' => 1, 'tagID' => 3, 'taggableID' => 6]);
            return;
        }
        $core('tag_to_object', ['objectID' => 1, 'tagID' => 1, 'objectTypeID' => 13], ['objectID' => 1, 'tagID' => 2, 'objectTypeID' => 13], ['objectID' => 1, 'tagID' => 3, 'objectTypeID' => 99]);
        foreach ([[1, 1], [3, 1]] as [$label, $thread]) {
            $core('label_object', ['labelID' => $label, 'objectTypeID' => 12, 'objectID' => $thread]);
        }
        $core('modification_log', ['logID' => 1, 'objectTypeID' => 22, 'objectID' => 5, 'userID' => 1, 'time' => self::NOW - 590, 'action' => 'trash', 'additionalData' => serialize(['reason' => 'Spam & co'])]);
        $core('modification_log', ['logID' => 2, 'objectTypeID' => 23, 'objectID' => 3, 'userID' => 2, 'time' => self::NOW - 950, 'action' => 'trash', 'additionalData' => serialize(['reason' => 'Off topic'])]);
        $this->phrase($core, 'wbb.thread.done', 'Sorted');
        if ($this->version === 6) {
            $forum('thread_form_option', ['optionID' => 1, 'optionTitle' => 'Length', 'showOrder' => 1], ['optionID' => 2, 'optionTitle' => 'Never asked', 'showOrder' => 2]);
            $forum('thread_form_option_value', ['postID' => 1, 'optionID' => 1, 'optionValue' => '4 metres']);
        }
    }

    /**
     * What is in posts, by the old forum's words for it.
     *
     * @return array<int, string>
     */
    private function texts(): array
    {
        $post = [6 => 'https://old.example/forum/index.php?thread/1-a-dinghy/&amp;postID=1#post1', 4 => 'https://old.example/forum/index.php/Thread/1-A-dinghy/?postID=1#post1', 3 => 'index.php?page=Thread&postID=1#post1'][$this->version] ?? '';
        $smiley = static fn (string $code, string $file): string => '<img src="https://old.example/forum/images/smilies/' . $file . '" class="smiley" alt="' . $code . '" height="23">';
        $list = "[list]\n[*]oars\n[*]bucket\n[/list]";
        return [
            1 => $this->text(
                "<p>A <strong>dinghy</strong> with <em>oars</em> {$smiley(':)', 'emojione/1f642.png')} {$smiley(':anchor:', 'anchor.png')}</p><ul><li>oars</li><li>bucket</li></ul><p>" . self::code('attach', 1, 'none', true) . '</p>',
                "A [b]dinghy[/b] with [i]oars[/i] :) :anchor:\n\n{$list}\n\n" . ($this->version === 4 ? '[attach=1,none][/attach]' : '[attach]1[/attach]'),
            ),
            2 => $this->text(
                '<woltlab-quote data-author="Cleo" data-link="' . $post . '"><p>A dinghy</p></woltlab-quote><p>How long is it, <woltlab-metacode data-name="user" data-attributes="' . base64_encode('[3]') . '">Cleo</woltlab-metacode>?</p>',
                $this->version === 2 ? "[quote][i]Original von Cleo[/i]\nA dinghy[/quote]\nHow long is it?" : "[quote='Cleo',{$post}]A dinghy[/quote]\nHow long is it?",
            ),
            3 => $this->text('<p>Buy my watches</p>', 'Buy my watches'), 4 => $this->text('<p>From the brig</p>', 'From the brig'), 5 => $this->text('<p>Near the pier?</p>', 'Near the pier?'), 6 => $this->text('<p>At the buoy</p>', 'At the buoy'),
            7 => $this->text('<p>Tie up <u>everything</u></p>', 'Tie up [u]everything[/u]'), 8 => $this->text('<p>Cards tonight</p>', 'Cards tonight'), 9 => $this->text('<p>Watches!</p>', 'Watches!'), 10 => $this->text('<p>Hello?</p>', 'Hello?'), 11 => $this->text('<p>Take me on</p>', 'Take me on'),
            12 => $this->text('<p>Hemp or nylon?</p>', 'Hemp or nylon?'), 13 => $this->text('<p>Hemp</p>', 'Hemp'), 14 => $this->text('<p>Nylon, as it stretches</p>', 'Nylon, as it stretches'), 15 => $this->text('<p>From 1902</p>', 'From 1902'),
        ];
    }

    /**
     * Posts: their thread, who wrote them, and what else is to be said of them.
     *
     * @return array<int, array{int, int, int}> thread, member, and how long ago
     */
    private static function written(): array
    {
        return [1 => [1, 3, 1000], 2 => [1, 4, 980], 3 => [1, 0, 970], 4 => [1, 5, 960], 5 => [2, 4, 900], 6 => [2, 3, 890], 7 => [3, 1, 800], 8 => [4, 3, 700], 9 => [5, 8, 600], 10 => [6, 0, 500], 11 => [8, 4, 400], 12 => [9, 4, 300], 13 => [9, 3, 290], 14 => [9, 2, 280], 15 => [10, 2, 200]];
    }

    /**
     * @param Closure(string, array<string, mixed>...): void $core
     * @param Closure(string, array<string, mixed>...): void $forum
     */
    private function posts(Closure $core, Closure $forum): void
    {
        foreach (self::written() as $id => [$thread, $by, $ago]) {
            $forum('post', [
                'postID' => $id, 'threadID' => $thread, 'userID' => $by ?: ($this->version === 3 ? 0 : null), 'username' => self::PEOPLE[$by][0] ?? 'Passer-by', 'time' => self::NOW - $ago, 'message' => $this->texts()[$id],
                'subject' => [1 => 'A dinghy with oars', 2 => 'Its *length*', 6 => 'RE: Where to moor?'][$id] ?? '', 'enableHtml' => $this->version === 6 ? 1 : 0, 'ipAddress' => $id === 1 ? ($this->version === 3 ? '192.0.2.7' : '::ffff:c000:207') : '',
                'isDeleted' => $id === 3 ? 1 : 0, 'deleteTime' => $id === 3 ? self::NOW - 950 : 0, 'isDisabled' => $id === 4 ? 1 : 0,
                ...$id === 2 ? ['editorID' => 2, 'lastEditTime' => self::NOW - 940, 'editCount' => 2] : [],
                ...$this->version === 3 ? ['deletedByID' => $id === 3 ? 2 : 0, 'deleteReason' => $id === 3 ? 'Off topic' : ''] : [],
            ]);
        }
        $files = [1 => ['dinghy.png', 14, 1], 2 => ['oars.txt', 14, 1], 3 => ['tides.txt', 15, 2]];
        foreach ($files as $id => [$name, $type, $of]) {
            $core('attachment', ['attachmentID' => $id, 'userID' => $id === 3 ? 4 : 3, 'downloads' => 7 * $id, 'uploadTime' => self::NOW - 1000, ...match ($this->version) {
                3 => ['containerID' => $of, 'containerType' => $type === 14 ? 'post' : 'pm', 'attachmentName' => $name],
                4 => ['objectTypeID' => $type, 'objectID' => $of, 'filename' => $name, 'fileHash' => self::hash($id, 'sha1')],
                default => ['objectTypeID' => $type, 'objectID' => $of, 'fileID' => 10 + $id],
            }]);
        }
        // One of the first post, one of an answer in another thread, and one of an answer where there is one already.
        foreach ([1 => [1, 'Buy & keep it?', ['Yes', 'No', 'Maybe']], 2 => [6, 'Pier or buoy?', ['Pier', 'Buoy']], 3 => [2, 'A third?', ['Why', 'Not']]] as $id => [$post, $question, $answers]) {
            $core('poll', ['pollID' => $id, 'question' => $question, 'time' => self::NOW - 1000, 'endTime' => $id === 1 ? self::NOW + 86_400 * 1200 : 0, ...$this->version === 3
                ? ['messageID' => $post, 'messageType' => 'post', 'choiceCount' => $id === 1 ? 2 : 1, 'votesNotChangeable' => $id === 1 ? 0 : 1]
                : ['objectTypeID' => 16, 'objectID' => $post, 'maxVotes' => $id === 1 ? 2 : 1, 'isChangeable' => $id === 1 ? 1 : 0, 'resultsRequireVote' => $id === 1 ? 1 : 0]]);
            foreach ($answers as $order => $answer) {
                $core('poll_option', ['pollID' => $id, 'showOrder' => $order, $this->version === 3 ? 'pollOptionID' : 'optionID' => $id * 10 + $order, $this->version === 3 ? 'pollOption' : 'optionValue' => $answer]);
            }
        }
        foreach ([[10, 4], [12, 4], [10, 2]] as [$option, $member]) {
            $core('poll_option_vote', ['pollID' => 1, $this->version === 3 ? 'pollOptionID' : 'optionID' => $option, 'userID' => $member]);
        }
    }

    /**
     * @param Closure(string, array<string, mixed>...): void $core
     * @param Closure(string, array<string, mixed>...): void $forum
     */
    private function rest(Closure $core, Closure $forum): void
    {
        $isSuite = $this->version === 6;
        $core('edit_history_entry', ['entryID' => 1, 'objectTypeID' => 21, 'objectID' => 2, 'userID' => 4, 'username' => 'Dara', 'time' => self::NOW - 980, 'obsoletedAt' => self::NOW - 940, 'message' => $this->text('<p>How <em>long</em>?</p>', 'How [i]long[/i]?')]);
        if ($isSuite) {
            foreach ([1 => ['Like', 'like.svg'], 2 => ['Thanks', 'thanks.svg'], 3 => ['Haha', 'haha.svg'], 4 => ['Confused', 'confused.svg'], 5 => ['Sad', 'sad.svg']] as $id => [$title, $icon]) {
                $this->phrase($core, "wcf.reactionType.title{$id}", $title);
                $core('reaction_type', ['reactionTypeID' => $id, 'title' => "wcf.reactionType.title{$id}", 'showOrder' => $id, 'iconFile' => $icon]);
            }
        }
        foreach ($isSuite ? [[1, 4, 1], [1, 2, 3], [2, 3, 4]] : [[1, 4, 1], [1, 2, -1]] as $id => [$post, $member, $kind]) {
            $core('like', ['likeID' => $id + 1, 'objectID' => $post, 'objectTypeID' => 17, 'userID' => $member, 'time' => self::NOW - 700, 'likeValue' => $isSuite ? 1 : $kind] + ($isSuite ? ['reactionTypeID' => $kind] : []));
        }
        $core('user_ignore', ['ignoreID' => 1, 'userID' => 4, 'ignoreUserID' => 8, 'time' => self::NOW - 600]);
        $core('user_follow', ['followID' => 1, 'userID' => 3, 'followUserID' => 4, 'time' => self::NOW - 600]);
        $core('user_rank', ['rankID' => 1, 'requiredPoints' => 0, 'rankTitle' => 'Cabin boy'], ['rankID' => 2, 'requiredPoints' => 300, 'rankTitle' => 'Mate']);

        // Hugo was not seen by the others, Bram came later; the second was never sent, the third is over, and of the fourth one is gone.
        foreach ([1 => ['Meet at the pier', 3, 500, 0, 0], 2 => ['Not yet', 3, 450, 0, 1], 3 => ['Keys', 1, 300, 1, 0], 4 => ['Farewell', 0, 200, 0, 0]] as $id => [$subject, $by, $ago, $isClosed, $isDraft]) {
            $core('conversation', ['conversationID' => $id, 'subject' => $subject, 'time' => self::NOW - $ago, 'userID' => $by ?: null, 'username' => self::PEOPLE[$by][0] ?? 'Jo', 'isClosed' => $isClosed, 'isDraft' => $isDraft]);
        }
        foreach ([1 => [1, 3, 500, $this->text('<p>Tomorrow at <strong>nine</strong>?</p>', 'Tomorrow at [b]nine[/b]?')], 2 => [1, 4, 400, $this->text('<p>Yes ' . self::code('attach', 3) . '</p>', 'Yes [attach=3][/attach]')], 3 => [1, 3, 300, $this->text('<p>Good</p>', 'Good')], 4 => [2, 3, 450, 'Not yet'], 5 => [3, 1, 300, 'Under the mat'], 6 => [4, 0, 200, 'So long']] as $id => [$of, $by, $ago, $text]) {
            $core('conversation_message', ['messageID' => $id, 'conversationID' => $of, 'userID' => $by ?: null, 'username' => self::PEOPLE[$by][0] ?? 'Jo', 'message' => $text, 'time' => self::NOW - $ago, 'enableHtml' => $isSuite ? 1 : 0, 'ipAddress' => $id === 1 ? '::ffff:c000:207' : '']);
        }
        foreach ([[1, 3, 0, 0, 10, 0], [1, 4, 0, 0, 350, 0], [1, 8, 0, 1, 10, 0], [1, 2, 0, 0, 10, 350], [2, 4, 0, 0, 0, 0], [3, 1, 1, 0, 10, 0], [3, 2, 2, 0, 10, 0], [4, 4, 0, 0, 10, 0], [4, 0, 0, 0, 10, 0]] as [$of, $member, $hides, $isUnseen, $visited, $joined]) {
            $core('conversation_to_user', ['conversationID' => $of, 'participantID' => $member ?: null, 'username' => self::PEOPLE[$member][0] ?? 'Jo', 'hideConversation' => $hides, 'isInvisible' => $isUnseen, 'lastVisitTime' => $visited > 0 ? self::NOW - $visited : 0]
                + ($isSuite ? ['joinedAt' => $joined > 0 ? self::NOW - $joined : 0] : []));
        }
        $core('conversation_label', ['labelID' => 1, 'userID' => 4, 'label' => 'Plans']);
        $core('conversation_label_to_object', ['labelID' => 1, 'conversationID' => 1]);

        $html = $isSuite ? ['enableHtml' => 1] : [];
        $core('comment', ['commentID' => 1, 'objectTypeID' => 18, 'objectID' => 3, 'time' => self::NOW - 400, 'userID' => 4, 'username' => 'Dara', 'message' => $this->text('<p>Nice <em>boat</em> <img src="x.png" class="smiley" alt=":)"></p>', 'Nice [i]boat[/i] :)')] + $html);
        $core('comment', ['commentID' => 2, 'objectTypeID' => 18, 'objectID' => 5, 'time' => self::NOW - 390, 'userID' => 3, 'username' => 'Cleo', 'message' => 'Between us'] + $html);
        $core('comment', ['commentID' => 3, 'objectTypeID' => 99, 'objectID' => 3, 'time' => self::NOW - 390, 'userID' => 3, 'username' => 'Cleo', 'message' => 'Elsewhere'] + $html);
        $core('comment_response', ['responseID' => 1, 'commentID' => 1, 'message' => 'Thanks']);

        $core('user_infraction_warning', ['userWarningID' => 1, 'userID' => 5, 'judgeID' => 2, 'time' => self::NOW - 500, 'expires' => self::NOW + 86_400 * 1200, 'title' => 'Shouting', 'reason' => 'In every thread', 'points' => 3, 'revoked' => 0]);
        $core('user_infraction_warning', ['userWarningID' => 2, 'userID' => 5, 'judgeID' => 2, 'time' => self::NOW - 400, 'expires' => 0, 'title' => 'Swearing', 'reason' => '', 'points' => 1, 'revoked' => 1]);
        foreach ([[24, 2, 3, 0, 'Too *long*'], [24, 2, 1, 1, ''], [25, 5, 3, 0, 'Shouts'], [24, 1, 4, 3, 'Turned down'], [27, 1, 4, 0, 'A message']] as $id => [$type, $about, $by, $status, $reason]) {
            $core('moderation_queue', ['queueID' => $id + 1, 'objectTypeID' => $type, 'objectID' => $about, 'userID' => $by, 'time' => self::NOW - 300 + $id, 'status' => $status, 'additionalData' => serialize(['message' => $reason])]);
        }
        if (!$isSuite) {
            $core('user_object_watch', ['watchID' => 1, 'objectTypeID' => 19, 'objectID' => 2, 'userID' => 3, 'notification' => 1], ['watchID' => 2, 'objectTypeID' => 20, 'objectID' => 2, 'userID' => 4]);
            return;
        }
        $forum('thread_user_status', ['userID' => 3, 'threadID' => 2, 'status' => 'watching'], ['userID' => 4, 'threadID' => 1, 'status' => 'ignoring']);
        $forum('board_user_status', ['userID' => 4, 'boardID' => 2, 'status' => 'threadsAndPosts'], ['userID' => 3, 'boardID' => 8, 'status' => 'ignoring'], ['userID' => 3, 'boardID' => 9, 'status' => 'threadsOnly'], ['userID' => 3, 'boardID' => 4, 'status' => 'normal']);
        foreach ([
            1 => ['com.woltlab.wcf.LegalNotice', 'text', 1, 0, '', 'Legal notice', '<p>Harbour <strong>Club</strong></p>', ''], 2 => ['com.woltlab.wcf.PrivacyPolicy', 'text', 1, 0, '', 'Privacy', '', ''], 3 => ['com.woltlab.wcf.CookiePolicy', 'text', 1, 0, '', 'Cookies', '<p>Many</p>', ''],
            4 => ['com.woltlab.wcf.generic4', 'html', 0, 0, '', 'Tide &amp; tables', '<h2>June</h2><p>High at 9</p>', 'tides'], 5 => ['com.woltlab.wcf.generic5', 'text', 0, 0, '', 'For the crew', '<p>Rota</p>', 'crew'], 6 => ['com.woltlab.wcf.generic6', 'text', 0, 1, '', 'Draft', '<p>Soon</p>', 'draft'],
            7 => ['com.woltlab.wcf.generic7', 'tpl', 0, 0, '', 'Made', '{$x}', 'made'],
        ] as $id => [$identifier, $type, $isSystems, $isDisabled, $permissions, $title, $content, $address]) {
            $core('page', ['pageID' => $id, 'identifier' => $identifier, 'name' => "Page {$id}", 'pageType' => $type, 'isDisabled' => $isDisabled, 'originIsSystem' => $isSystems, 'permissions' => $permissions]);
            $core('page_content', ['pageContentID' => $id, 'pageID' => $id, 'languageID' => 1, 'title' => $title, 'content' => $content, 'customURL' => $address]);
        }
        $core('page_content', ['pageContentID' => 11, 'pageID' => 1, 'languageID' => 2, 'title' => 'Impressum', 'content' => '<p>Hafen</p>']);
        $core('acl_simple_to_group', ['objectTypeID' => 26, 'objectID' => 5, 'groupID' => 7]);
        $core('article', ['articleID' => 1], ['articleID' => 2]);
        $core('notice', ['noticeID' => 1]);
    }

    /**
     * @param Closure(string, array<string, mixed>...): void $core
     * @param Closure(string, array<string, mixed>...): void $forum
     */
    private function restOf3(Closure $core, Closure $forum): void
    {
        $core('user_blacklist', ['userID' => 4, 'blackUserID' => 8, 'time' => self::NOW - 600]);
        $core('user_whitelist', ['userID' => 3, 'whiteUserID' => 4]);
        $core('user_guestbook', ['entryID' => 1, 'ownerID' => 3, 'userID' => 4, 'username' => 'Dara', 'message' => 'Nice [i]boat[/i] :)', 'time' => self::NOW - 400, 'commentTime' => self::NOW - 300], ['entryID' => 2, 'ownerID' => 5, 'userID' => 3, 'username' => 'Cleo', 'message' => 'Between us', 'time' => self::NOW - 390]);
        // Three that belong together, one to somebody the others do not see, one never sent, and an answer to one that is gone.
        foreach ([1 => [1, 3, 'Meet at the pier', 'Tomorrow at [b]nine[/b]?', 500, 0], 2 => [1, 4, 'RE: Meet at the pier', 'Yes [attach]3[/attach]', 400, 0], 3 => [1, 3, 'RE: Meet at the pier', 'Good', 300, 0], 4 => [0, 3, 'Cast off', 'At ten', 250, 0], 5 => [0, 3, 'Not yet', 'Not yet', 200, 1], 7 => [6, 1, 'RE: Keys', 'Under the mat', 100, 0]] as $id => [$parent, $by, $subject, $text, $ago, $isDraft]) {
            $core('pm', ['pmID' => $id, 'parentPmID' => $parent, 'userID' => $by, 'username' => self::PEOPLE[$by][0], 'subject' => $subject, 'message' => $text, 'time' => self::NOW - $ago, 'isDraft' => $isDraft]);
        }
        foreach ([[1, 4, 1, 0, 0, 1], [2, 3, 0, 0, 0, 1], [3, 4, 1, 0, 0, 0], [4, 4, 0, 1, 0, 1], [4, 8, 0, 0, 1, 1], [7, 2, 0, 0, 0, 1]] as [$message, $to, $folder, $isDeleted, $isBlind, $isViewed]) {
            $core('pm_to_user', ['pmID' => $message, 'recipientID' => $to, 'recipient' => self::PEOPLE[$to][0], 'folderID' => $folder, 'isDeleted' => $isDeleted, 'isBlindCopy' => $isBlind, 'isViewed' => $isViewed]);
        }
        $core('pm_folder', ['folderID' => 1, 'userID' => 4, 'folderName' => 'Plans']);
        $forum('thread_subscription', ['userID' => 3, 'threadID' => 2, 'enableNotification' => 1]);
        $forum('board_subscription', ['userID' => 4, 'boardID' => 2]);
        $forum('thread_rating', ['threadID' => 1, 'rating' => 5, 'userID' => 4]);
    }

    /** @param Closure(string, array<string, mixed>...): void $add */
    private function writeVersion2(Closure $add): void
    {
        foreach (['url2board' => 'https://old.example/forum', 'ban_name' => "boss*\nskipper", 'ban_email' => '*@spam.example troll@bad.example', 'default_prefix' => "[Swap]\n[Free]"] as $name => $value) {
            $add('options', ['optionid' => ++$this->phrases, 'varname' => $name, 'value' => $value]);
        }
        $add('languages', ['itemid' => 1, 'languagepackid' => 1, 'itemname' => 'LANG_GLOBAL_ENCODING', 'item' => 'ISO-8859-1']);
        $add('smilies', ['smilieid' => 1, 'smiliepath' => '{imagefolder}/smilies/smile.gif', 'smilietitle' => 'smile', 'smiliecode' => ':)', 'smilieorder' => 1], ['smilieid' => 2, 'smiliepath' => '{imagefolder}/smilies/anchor.png', 'smilietitle' => 'Anchor', 'smiliecode' => ':anchor:', 'smilieorder' => 2]);
        $add('bbcodes', ['bbcodeid' => 1, 'bbcodetag' => 'glow']);

        // It has no group for all with guests in it, and none its leaders fill.
        $rights = ['can_view_board', 'can_enter_board', 'can_read_thread', 'can_start_topic', 'can_reply_topic', 'can_reply_own_topic', 'can_post_without_moderation', 'a_can_use_acp', 'm_can_post_edit', 'can_view_profile'];
        foreach ($rights as $id => $name) {
            $add('groupvariables', ['variableid' => $id + 1, 'variablename' => $name]);
        }
        foreach (array_diff_key(self::GROUPS, [1 => true, 8 => true]) as $id => [$title, $description, $kind]) {
            $add('groups', ['groupid' => $id, 'title' => $title, 'grouptype' => [2 => 1, 3 => 4, 6 => 5, 7 => 6][$id] ?? 2, 'useronlinemarking' => $id === 6 ? '<span style="color: #cc0000">%s</span>' : '%s', 'description' => $description]);
            foreach (array_slice($rights, 0, 7) as $number => $name) {
                $add('groupvalues', ['groupid' => $id, 'variableid' => $number + 1, 'value' => $id === 2 ? ($number < 3 ? '1' : '0') : ($id > 5 ? '0' : '1')]);
            }
            $add('groupvalues', ['groupid' => $id, 'variableid' => 8, 'value' => in_array($id, [4], true) ? '1' : '0'], ['groupid' => $id, 'variableid' => 9, 'value' => in_array($id, [4, 5, 10], true) ? '1' : '0'], ['groupid' => $id, 'variableid' => 10, 'value' => $id < 4 ? '1' : '0']);
        }
        $add('groupleaders', ['groupid' => 7, 'userid' => 3]);
        $add('avatars', ['avatarid' => 1, 'avatarextension' => 'png', 'userid' => 3]);
        foreach (self::PEOPLE as $id => [$name, $groups]) {
            $add('users', [
                'userid' => $id, 'username' => $id === 3 ? 'Cleo &#1071;' : $name, 'email' => "member{$id}@old.example", 'regdate' => self::NOW - 100_000 + $id, 'lastvisit' => self::NOW - 100 * $id, 'lastactivity' => self::NOW - 100 * $id - 50, 'activation' => $id === 6 ? 4711 : 1, 'blocked' => $id === 5 ? 1 : 0,
                ...$id === 3 ? ['password' => md5(self::PASSWORD), 'sha1_password' => sha1(self::PASSWORD), 'title' => 'Sailor &#38; cook', 'homepage' => 'http://cleo.example', 'birthday' => '1990-07-14', 'avatarid' => 1, 'timezoneoffset' => '-5', 'signature' => 'See [b]you[/b] :anchor:'] : [],
                ...$id === 4 ? ['password' => md5(self::PASSWORD), 'invisible' => 1] : [],
            ]);
            $add('userfields', ['userid' => $id] + ($id === 3 ? ['field1' => 'Pier & 7', 'field2' => '', 'field3' => 'Cook', 'field20' => 'Sail & oar', 'field22' => "Bowline"] : []));
            foreach ([3, ...array_diff($groups, [8])] as $group) {
                $add('user2groups', ['userid' => $id, 'groupid' => $group]);
            }
        }
        foreach ([1 => ['Location', 0, 'text', ''], 2 => ['Hobbies', 0, 'text', ''], 3 => ['Occupation', 0, 'text', ''], 20 => ['Boat &amp; oar', 0, 'select', "Sail & oar\nMotor"], 22 => ['Knots', 1, 'text', '']] as $id => [$title, $hidden, $type, $choices]) {
            $add('profilefields', ['profilefieldid' => $id, 'title' => $title, 'description' => $id === 20 ? 'What you sail' : '', 'required' => $id === 20 ? 1 : 0, 'hidden' => $hidden, 'fieldorder' => $id, 'fieldtype' => $type, 'fieldoptions' => $choices]);
        }
        foreach ([[1, 3, 0, 0, 'Cabin boy'], [2, 3, 30, 0, 'Mate'], [3, 3, 30, 2, 'Mate (f)'], [4, 4, 0, 0, 'Admiral']] as [$id, $group, $posts, $gender, $title]) {
            $add('ranks', ['rankid' => $id, 'groupid' => $group, 'needposts' => $posts, 'gender' => $gender, 'ranktitle' => $title]);
        }

        foreach (self::FORUMS + [12 => [0, 'Locked', '']] as $id => [$parent, $title, $description]) {
            $add('boards', [
                'boardid' => $id, 'boardorder' => $id, 'parentid' => $parent, 'title' => $title, 'description' => $description, 'isboard' => $id === 1 ? 0 : 1, 'externalurl' => $id === 5 ? 'https://shop.example/' : '', 'closed' => $id === 8 ? 1 : 0,
                'invisible' => $id === 7 ? 2 : 0, 'countuserposts' => $id === 8 ? 0 : 1, 'password' => $id === 12 ? 'sesame' : '', 'prefix' => $id === 2 ? "[For sale]\n[Wanted]" : '', 'prefixuse' => [2 => 3, 9 => 1][$id] ?? 0,
            ]);
        }
        $columns = ['view' => ['can_view_board', 'can_enter_board'], 'read' => ['can_read_thread'], 'start' => ['can_start_topic'], 'reply' => ['can_reply_topic'], 'answer' => ['can_reply_own_topic'], 'freely' => ['can_post_without_moderation'], 'checked' => ['can_post_without_moderation']];
        foreach ([3 => [2 => self::SAID[3][1], 3 => self::SAID[3][1]] + self::SAID[3], 6 => [3 => ['reply' => false, 'answer' => true], 5 => ['reply' => true]]] + self::SAID as $board => $groups) {
            foreach (array_diff_key($groups, [1 => true]) as $group => $says) {
                $add('permissions', ['boardid' => $board, 'groupid' => $group, ...array_merge(...array_map(static fn (string $right, bool $given): array => array_fill_keys($columns[$right], $given ? 1 : 0), array_keys($says), $says))]);
            }
        }
        $add('moderators', ['userid' => 3, 'boardid' => 2]);
        $add('access', ['userid' => 4, 'boardid' => 3]);

        foreach ([
            1 => [2, 3, 'A dinghy with oars', 1000, ['views' => 120, 'important' => 1, 'prefix' => '[For sale]']], 2 => [2, 4, 'Where to moor?', 900, ['closed' => 1]], 3 => [4, 1, 'Storm warning', 800, ['important' => 2]], 4 => [3, 3, 'Cabin talk', 700, []],
            6 => [2, 0, 'Is anybody there?', 500, ['visible' => 0]], 7 => [4, 3, 'A dinghy with oars', 1000, ['closed' => 3, 'pollid' => 1]], 8 => [6, 4, 'Dara applies', 400, []], 9 => [9, 4, 'Which rope?', 300, ['prefix' => '[Swap]']], 10 => [8, 2, 'An old logbook &#1071;', 200, ['prefix' => 'Old']],
        ] as $id => [$board, $by, $topic, $ago, $more]) {
            $add('threads', ['threadid' => $id, 'boardid' => $board, 'topic' => $topic, 'starttime' => self::NOW - $ago, 'starterid' => $by, 'starter' => self::PEOPLE[$by][0] ?? 'Passer-by', ...$more]);
        }
        $add('announcements', ['boardid' => 4, 'threadid' => 3], ['boardid' => 2, 'threadid' => 3]);
        foreach (array_diff_key(self::written(), [3 => true, 9 => true]) as $id => [$thread, $by, $ago]) {
            $add('posts', [
                'postid' => $id, 'threadid' => $thread, 'userid' => $by, 'username' => self::PEOPLE[$by][0] ?? 'Passer-by', 'posttime' => self::NOW - $ago, 'message' => $this->texts()[$id], 'posttopic' => [1 => 'A dinghy with oars', 2 => 'Its *length*', 6 => 'RE: Where to moor?'][$id] ?? '',
                'ipaddress' => $id === 1 ? '192.0.2.7' : '', 'visible' => $id === 4 ? 0 : 1, ...$id === 2 ? ['editorid' => 2, 'edittime' => self::NOW - 940, 'editcount' => 2] : [],
            ]);
        }
        foreach ([1 => ['dinghy', 'png', 1, 0], 2 => ['oars', 'txt', 1, 0], 3 => ['tides', 'txt', 0, 2]] as $id => [$name, $kind, $post, $message]) {
            $add('attachments', ['attachmentid' => $id, 'postid' => $post, 'privatemessageid' => $message, 'attachmentname' => $name, 'attachmentextension' => $kind, 'userid' => $id === 3 ? 4 : 3, 'uploadtime' => self::NOW - 1000, 'counter' => 7 * $id]);
        }
        $add('polls', ['pollid' => 1, 'threadid' => 1, 'question' => 'Buy & keep it?', 'starttime' => self::NOW - 1000, 'choicecount' => 2, 'timeout' => 0]);
        foreach (['Yes' => 2, 'No' => 0, 'Maybe' => 1] as $answer => $votes) {
            $add('polloptions', ['polloptionid' => ++$this->phrases, 'pollid' => 1, 'polloption' => $answer, 'votes' => $votes]);
        }
        foreach ([1 => [3, 'Meet at the pier', 'Tomorrow at [b]nine[/b]?', 500], 2 => [4, 'RE: Meet at the pier', 'Yes [attach]3[/attach]', 400], 3 => [3, 'RE: Meet at the pier', 'Good', 300], 4 => [3, 'Cast off', 'At ten', 250], 7 => [1, 'Keys', 'Under the mat', 100]] as $id => [$by, $subject, $text, $ago]) {
            $add('privatemessage', ['privatemessageid' => $id, 'senderid' => $by, 'subject' => $subject, 'message' => $text, 'sendtime' => self::NOW - $ago]);
        }
        foreach ([[1, 4, 1, 0, 0, 1], [2, 3, 0, 0, 0, 1], [3, 4, 1, 0, 0, 0], [4, 4, 0, 1, 0, 1], [4, 8, 0, 0, 1, 1], [7, 2, 0, 0, 0, 1]] as [$message, $to, $folder, $isDeleted, $isBlind, $isViewed]) {
            $add('privatemessagereceipts', ['privatemessageid' => $message, 'recipientid' => $to, 'folderid' => $folder, 'deletepm' => $isDeleted, 'blindcopy' => $isBlind, 'view' => $isViewed]);
        }
        $add('folders', ['folderid' => 1, 'userid' => 4, 'title' => 'Plans']);
        $add('subscribethreads', ['userid' => 3, 'threadid' => 2, 'emailnotify' => 1]);
        $add('subscribeboards', ['userid' => 4, 'boardid' => 2]);
        $add('events', ['eventid' => 1]);
    }
}
