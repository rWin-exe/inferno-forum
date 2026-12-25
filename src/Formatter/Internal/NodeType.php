<?php

declare(strict_types=1);

namespace Inferno\Formatter\Internal;

/**
 * @internal
 */
enum NodeType
{
    // Blocks
    case Document;
    case Paragraph;
    case Heading;
    case BulletList;
    case OrderedList;
    case ListItem;
    case Blockquote;
    case CodeBlock;
    case Rule;
    case Table;
    case TableRow;
    case TableCell;
    case Quote;
    case Spoiler;

    // Inlines
    case Text;
    case LineBreak;
    case Strong;
    case Emphasis;
    case Strike;
    case Code;
    case InlineSpoiler;
    case Link;
    case Image;
    case Mention;
    case Attachment;
    /** ":name:" that may be one of the board's own emoji; the literal is the name. */
    case Emoji;
}
