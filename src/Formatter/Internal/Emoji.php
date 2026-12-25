<?php

declare(strict_types=1);

namespace Inferno\Formatter\Internal;

/**
 * The built-in emoji by name (":fire:" → 🔥), in the groups and the order the
 * editor offers them. The board's own (Inferno\Emoji) cannot take these names,
 * so a new name here takes an existing own emoji's place: add with care.
 *
 * @internal
 */
final class Emoji
{
    public const array FACES = [
        'smile' => '😄', 'smiley' => '😃', 'grinning' => '😀', 'grin' => '😁', 'laughing' => '😆', 'joy' => '😂',
        'rofl' => '🤣', 'slightly_smiling_face' => '🙂', 'upside_down_face' => '🙃', 'wink' => '😉', 'blush' => '😊',
        'innocent' => '😇', 'smiling_face_with_three_hearts' => '🥰', 'heart_eyes' => '😍', 'star_struck' => '🤩',
        'kissing_heart' => '😘', 'yum' => '😋', 'stuck_out_tongue' => '😛', 'stuck_out_tongue_winking_eye' => '😜',
        'thinking' => '🤔', 'face_with_raised_eyebrow' => '🤨', 'neutral_face' => '😐', 'expressionless' => '😑',
        'unamused' => '😒', 'roll_eyes' => '🙄', 'smirk' => '😏', 'grimacing' => '😬', 'relieved' => '😌',
        'relaxed' => '☺️', 'sweat_smile' => '😅', 'sweat' => '😓', 'confused' => '😕', 'worried' => '😟',
        'slightly_frowning_face' => '🙁', 'frowning' => '😦', 'disappointed' => '😞', 'pensive' => '😔',
        'open_mouth' => '😮', 'astonished' => '😲', 'flushed' => '😳', 'exploding_head' => '🤯', 'cry' => '😢',
        'sob' => '😭', 'scream' => '😱', 'angry' => '😠', 'rage' => '😡', 'sunglasses' => '😎', 'nerd_face' => '🤓',
        'sleeping' => '😴', 'mask' => '😷', 'partying_face' => '🥳', 'hugs' => '🤗', 'see_no_evil' => '🙈', 'skull' => '💀',
        'ghost' => '👻', 'robot' => '🤖', 'poop' => '💩',
    ];
    public const array HANDS = [
        '+1' => '👍', '-1' => '👎', 'ok_hand' => '👌', 'clap' => '👏', 'wave' => '👋', 'pray' => '🙏', 'muscle' => '💪',
        'raised_hands' => '🙌', 'raised_hand' => '✋', 'crossed_fingers' => '🤞', 'handshake' => '🤝', 'point_up' => '☝️',
        'point_down' => '👇', 'point_left' => '👈', 'point_right' => '👉', 'v' => '✌️', 'shrug' => '🤷',
        'facepalm' => '🤦', 'eyes' => '👀',
    ];
    public const array SYMBOLS = [
        'heart' => '❤️', 'broken_heart' => '💔', 'fire' => '🔥', 'star' => '⭐', 'sparkles' => '✨', 'boom' => '💥',
        'zzz' => '💤', '100' => '💯', 'white_check_mark' => '✅', 'heavy_check_mark' => '✔️', 'x' => '❌',
        'heavy_plus_sign' => '➕', 'arrow_right' => '➡️', 'warning' => '⚠️', 'no_entry' => '⛔', 'stop_sign' => '🛑',
        'question' => '❓', 'exclamation' => '❗', 'zap' => '⚡', 'new' => '🆕', 'speech_balloon' => '💬',
        'globe_with_meridians' => '🌐', 'checkered_flag' => '🏁',
    ];
    public const array THINGS = [
        'tada' => '🎉', 'confetti_ball' => '🎊', 'balloon' => '🎈', 'trophy' => '🏆', 'medal' => '🏅', 'gift' => '🎁',
        'gem' => '💎', 'rocket' => '🚀', 'bulb' => '💡', 'bug' => '🐛', 'lock' => '🔒', 'key' => '🔑', 'link' => '🔗',
        'memo' => '📝', 'pencil2' => '✏️', 'book' => '📖', 'books' => '📚', 'calendar' => '📅', 'hourglass' => '⌛',
        'bell' => '🔔', 'mega' => '📣', 'pushpin' => '📌', 'paperclip' => '📎', 'mag' => '🔍', 'email' => '📧',
        'package' => '📦', 'computer' => '💻', 'hammer' => '🔨', 'wrench' => '🔧', 'gear' => '⚙️', 'cake' => '🎂',
        'coffee' => '☕', 'beer' => '🍺', 'beers' => '🍻', 'champagne' => '🍾', 'pizza' => '🍕', 'sunny' => '☀️',
        'moon' => '🌙', 'rainbow' => '🌈', 'snowflake' => '❄️', 'christmas_tree' => '🎄', 'earth_africa' => '🌍',
        'cat' => '🐱', 'dog' => '🐶', 'penguin' => '🐧', 'elephant' => '🐘', 'unicorn' => '🦄',
    ];
    /** Further names, for characters above or variants of them. */
    private const array MORE_NAMES = [
        'thumbsup' => '👍', 'thumbsdown' => '👎', 'slight_smile' => '🙂', 'man_shrugging' => '🤷‍♂️',
        'woman_shrugging' => '🤷‍♀️', 'man_facepalming' => '🤦‍♂️', 'woman_facepalming' => '🤦‍♀️', 'birthday' => '🎂',
    ];
    // "+" and not "...": the name "100" is a number to PHP, and spreading would renumber it.
    public const array MAP = self::FACES + self::HANDS + self::SYMBOLS + self::THINGS + self::MORE_NAMES;
}
