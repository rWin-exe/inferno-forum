<?php

declare(strict_types=1);

return [
    'title' => 'Spam cleaner',
    'lead' => 'Removes the spam account {name} in one step.',
    'summary' => '{messages, plural, one {# message} other {# messages}} · joined {joined}',
    'ban' => 'Ban the account permanently',
    'remove_content' => 'Delete their {threads, plural, one {# thread} other {# threads}}{profile_posts, plural, =0 { and } other {, }}{posts, plural, one {# reply} other {# replies}}{profile_posts, plural, =0 {} one { and # profile post} other { and # profile posts}}',
    'remove_content_hint' => 'Deleted content stays restorable by moderators. Their votes for suggestions and helpful answers are withdrawn for good.',
    'remove_conversations' => 'Delete the {count, plural, one {private conversation} other {# private conversations}} they started that nobody answered',
    'remove_conversations_hint' => 'Deleted for everyone in them, for good. Conversations others have written in stay.',
    'clear_profile' => 'Empty their profile: avatar, signature, about, website and title',
    'block_domain' => 'Block new registrations from {domain}',
    'block_domain_hint' => 'Only for disposable or spam domains, never for common mail providers.',
    'block_addresses' => 'Keep new accounts from {count, plural, one {the IP address} other {the # IP addresses}} they used in the last 30 days',
    'block_addresses_hint' => 'Members on these addresses still sign in and post. An IPv6 address blocks its /64 network.',
    'block_days' => 'For how many days',
    'block_days_hint' => 'At most {max, plural, one {# day} other {# days}}.',
    'addresses_shared' => '{count, plural, one {One address they used is} other {# addresses they used are}} left out, because established members use them too.',
    'ips' => 'IP addresses used in the last 30 days:',
    'ips_shared' => 'Used in the last 30 days, and by established members too:',
    'newcomers' => 'Other new accounts used these addresses. Perhaps they belong to the same person:',
    'submit' => 'Clean up',
    'confirm' => 'Clean up the account {name}?',
    'done' => 'Cleaned up: {threads, plural, one {# thread} other {# threads}}{profile_posts, plural, =0 { and } other {, }}{posts, plural, one {# reply} other {# replies}}{profile_posts, plural, =0 {} one { and # profile post} other { and # profile posts}} deleted{votes, plural, =0 {} one {, # vote withdrawn} other {, # votes withdrawn}}{conversations, plural, =0 {} one {, # conversation removed} other {, # conversations removed}}{addresses, plural, =0 {} one {, # address blocked from registering} other {, # addresses blocked from registering}}{skipped, plural, =0 {} other {; # items skipped (no permission)}}.',
    'refused_staff' => 'Staff accounts and your own account cannot be cleaned up.',
    'refused_established' => 'This member has more than {max, plural, one {# message} other {# messages}}. The spam cleaner only removes new accounts; use the member tools instead.',
];
