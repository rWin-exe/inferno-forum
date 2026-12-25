<?php

declare(strict_types=1);

return [
    'title' => 'Privacy',
    'deleted_member' => 'Deleted member',
    'export_title' => 'Download your data',
    'export_lead' => 'A ZIP archive with your profile and settings, threads, posts, conversation messages, reactions, bookmarks, watched content, poll votes, warnings, sign-in history and the files you uploaded, in JSON files that other software can read.',
    'export_button' => 'Download my data',
    'export_limit' => 'You can download your data three times a day.',
    'export_readme' => "Your personal data from {board}\n\nAccount: {name}\nExported: {date}\n\naccount.json – profile, settings and statistics\nthreads.json – threads you started\nthread_fields.json – what your threads say to the fields of their forums, such as a price\nposts.json – your posts as you wrote them\nscheduled_threads.json – threads you scheduled that are not published yet\nearly_posts.json – texts you wrote before signing in that are not published yet\npost_versions.json – earlier versions of posts you edited\nconversation_messages.json – messages you wrote in private conversations\nreactions.json – reactions you gave\nhelpful_votes.json – replies you voted helpful\nsuggestion_votes.json – suggestions you support\nbookmarks.json – your bookmarks and notes\nwatched_threads.json, watched_forums.json, followed_tags.json – what you watch and follow\nignored_members.json, ignored_forums.json – members and forums you ignore\nfollowing.json – members you follow\nprofile_posts.json – what you wrote on member profiles\npoll_votes.json – your votes in polls\nwarnings.json – warnings you received\nreply_bans.json – threads a moderator stopped you from replying to\naccepted_terms.json – the terms and privacy policy versions you accepted\naccepted_forum_rules.json – forums whose rules you accepted\ngroup_requests.json – groups you asked to join, and the answers\nled_groups.json – groups you lead\ninvitations.json, invited_members.json – your invitations and who joined with them\ntrophies.json – trophies you earned\npasskeys.json – your passkeys (names and dates, no keys)\napi_keys.json – API keys that act as you (names, scopes and dates, never the keys)\nconnected_accounts.json – accounts at other services you sign in with (provider, identifier and address)\npush_devices.json – browsers that receive your push notifications\nemails.json – which kinds of e-mails the board sent you lately, and whether they arrived\nsign_ins.json – sign-in attempts to your account\nip_addresses.json – every IP address the board keeps of you, with where and when it was recorded\nsessions.json – where you are signed in now\nregistration_request.json – what you wrote when you asked to join, if the board approves new members\ncontact_messages.json – what you wrote to the team through the contact form, and its replies\ndrafts.json – unsent drafts\nsaved_replies.json – your saved replies, if you are on the team\nuploads.json and uploads/ – files you attached\navatar.webp – your avatar, if you set one\n\nTimes are in UTC (ISO 8601).\n",
    'delete_title' => 'Delete your account',
    'delete_lead_grace' => 'Your account is deleted {days, plural, one {# day} other {# days}} after you ask. Until then you can sign in and keep it.',
    'delete_lead_now' => 'Your account is deleted as soon as you confirm.',
    'delete_goes' => 'Your profile, e-mail address, password, settings, sign-in history and IP addresses are deleted, and so are your bookmarks, watched content, alerts, drafts and the reactions you gave.',
    'delete_content_kept' => 'Your threads and posts stay, shown as written by “Deleted member”.',
    'delete_content_removed' => 'Your posts are removed, and so are the threads you started that nobody else replied to. Threads others replied to keep your opening post, without your name.',
    'delete_conversations' => 'Private conversations stay readable for the other participants, without your name.',
    'understood' => 'I understand that a deleted account cannot be restored.',
    'confirm_required' => 'Please confirm that you understand.',
    'delete_button' => 'Delete my account',
    'scheduled' => 'Your account will be deleted on {date}. We have sent you an e-mail about it.',
    'scheduled_notice' => 'Your account will be deleted on {date}. Until then you can keep it.',
    'cancel_button' => 'Keep my account',
    'cancelled' => 'Your account will not be deleted.',
    'deleted_now' => 'Your account has been deleted.',
    'refused_staff' => 'Staff accounts cannot be deleted. Ask an administrator to remove your staff rights first.',
    'pending_banner' => 'Your account is scheduled for deletion.',
];
