<?php

declare(strict_types=1);

namespace Inferno\Settings;

use Inferno\Media\EmbedSites;

/**
 * Every board-level option, its type, default and Admin CP grouping.
 * Values live in the "options" table; anything not stored uses default().
 */
enum Setting: string
{
    case BoardTitle = 'board_title';
    case BoardDescription = 'board_description';
    case ContactEmail = 'contact_email';
    case BoardClosed = 'board_closed';
    case BoardClosedMessage = 'board_closed_message';
    /** When a closed board expects to reopen (a Unix time), or 0 when nobody knows. */
    case BoardReopensAt = 'board_reopens_at';
    case DefaultTheme = 'default_theme';
    case DefaultLocale = 'default_locale';
    case DetectBrowserLanguage = 'detect_browser_language';
    /** For visitors whose browser or account names none, and for e-mails to people without an account. */
    case DefaultTimezone = 'default_timezone';
    /** Whether e-mails about new posts quote how they begin. */
    case MailExcerpts = 'mail_excerpts';
    case MissedMailDays = 'missed_mail_days';
    case PushNotifications = 'push_notifications';
    /** What the board's address shows: the forum list, the latest threads or the featured ones. */
    case StartPage = 'start_page';
    /** How many featured threads the forum list shows at the top (0: none). */
    case FeaturedOnIndex = 'featured_on_index';

    // Appearance (edited on its own Admin CP page, not with the other settings)
    /** The accent colour as "#rrggbb", or '' for the built-in one. */
    case AccentColour = 'accent_colour';
    case BackgroundTone = 'appearance_tone';
    case Corners = 'appearance_corners';
    case CustomCss = 'custom_css';
    /** The generated stylesheet of accent, tone and corners. */
    case ThemeStylesheet = 'appearance_theme_file';
    case CustomStylesheet = 'appearance_custom_file';
    case Logo = 'appearance_logo';
    case LogoDark = 'appearance_logo_dark';
    /** Whether the board's name stays next to a logo. */
    case LogoWithTitle = 'appearance_logo_title';
    /** The base name of the site icon's files ("icon-<hash>"), or '' for the built-in flame. */
    case SiteIcon = 'appearance_icon';

    /** Who may create an account: everyone, only people with an invitation, or nobody (RegistrationMode). */
    case RegistrationMode = 'registration_mode';
    /** How many people a member may invite within 30 days (0: any number). */
    case InvitationLimit = 'invitation_limit';
    /** Whether guests can write a reply or thread first and sign up afterwards. */
    case WriteFirst = 'write_first';
    case EmailVerification = 'email_verification';
    case ApproveRegistrations = 'approve_registrations';
    case UsernameMinLength = 'username_min_length';
    case UsernameMaxLength = 'username_max_length';
    case ReservedUsernames = 'reserved_usernames';
    case BlockedEmailDomains = 'blocked_email_domains';
    case RegistrationCheck = 'registration_check';
    case RegistrationQuestion = 'registration_question';
    case RegistrationAnswers = 'registration_answers';
    /** Days after which accounts that never confirmed their e-mail address, and never posted, are removed (0: kept). */
    case UnconfirmedAccountDays = 'unconfirmed_account_days';

    case StaffTwoStep = 'staff_two_step';
    case UsernameChangeDays = 'username_change_days';
    case ConfirmationMinutes = 'confirmation_minutes';
    case FormerNameDays = 'former_name_days';

    case ThreadsPerPage = 'threads_per_page';
    case PostsPerPage = 'posts_per_page';
    case MaxMessageLength = 'max_message_length';
    case FloodSeconds = 'flood_seconds';
    case EditTimeLimitMinutes = 'edit_time_limit';
    case EditHistoryDays = 'edit_history_days';
    case NewMemberModeratedPosts = 'new_member_moderated_posts';
    case NewMemberMaxLinks = 'new_member_max_links';
    case MediaEmbeds = 'media_embeds';
    case PeertubeServers = 'peertube_servers';
    case ExternalImages = 'external_images';
    case LinkPreviews = 'link_previews';
    case LinkPreviewExceptions = 'link_preview_exceptions';
    case MaxTagsPerThread = 'max_tags_per_thread';
    case ThreadEventNames = 'thread_event_names';
    case FilteredWords = 'filtered_words';
    case FilteredWordsAction = 'filtered_words_action';
    /** How many established members must report a post before the board holds it for approval (0: never). */
    case ReportHoldThreshold = 'report_hold_threshold';
    /** Messages and days of membership a member needs before their report counts towards a hold. */
    case ReportHoldMinMessages = 'report_hold_min_messages';
    case ReportHoldMinDays = 'report_hold_min_days';
    case SpamCleanerMaxMessages = 'spam_cleaner_max_messages';

    case ExpertMinSolutions = 'expert_min_solutions';
    case ExpertWindowDays = 'expert_window_days';
    case ExpertVotesPerSolution = 'expert_votes_per_solution';

    case MaxAttachmentKilobytes = 'max_attachment_kb';
    /** Longest side of uploaded pictures in pixels; larger ones are scaled down (0 keeps them as they are). */
    case MaxImageSide = 'max_image_side';
    case AttachmentExtensions = 'attachment_extensions';
    case MaxAttachmentsPerPost = 'max_attachments_per_post';

    case AccountDeletionDays = 'account_deletion_days';
    case DeletedMemberContent = 'deleted_member_content';
    case IpRetentionDays = 'ip_retention_days';
    /** Who may use the contact form: everyone, members or nobody. */
    case ContactForm = 'contact_form';
    /** Days a closed contact message is kept (0 = until someone deletes it). */
    case ContactRetentionDays = 'contact_retention_days';
    /** Days the e-mail log is kept. */
    case MailLogDays = 'mail_log_days';
    /** Changes whenever an administrator changes a text (PhraseOverrides); '' while none was. */
    case PhraseVersion = 'phrase_version';

    case OnlineWindowMinutes = 'online_window';
    case ReadMarkingDays = 'read_marking_days';
    case GuestCacheSeconds = 'guest_cache_seconds';

    case IndexNow = 'indexnow';

    public function default(): string|int|bool
    {
        return match ($this) {
            self::BoardTitle => 'Inferno Forum',
            self::BoardDescription => 'A community powered by Inferno Forum.',
            self::ContactEmail => '',
            self::BoardClosed => false,
            self::BoardClosedMessage => '', // empty: a standard message in each visitor's language
            self::BoardReopensAt => 0,
            self::DefaultTheme => 'auto',
            self::DefaultLocale => 'en',
            self::DetectBrowserLanguage => true,
            self::DefaultTimezone => 'UTC',
            self::RegistrationMode => 'open',
            self::InvitationLimit => 5,
            self::WriteFirst => true,
            self::EmailVerification => false,
            self::ApproveRegistrations => false,
            self::UnconfirmedAccountDays => 0,
            self::UsernameMinLength => 3,
            self::UsernameMaxLength => 25,
            self::ReservedUsernames => "admin\nadministrator\nmoderator\nstaff\nsupport\nsystem\nroot\nguest",
            self::ThreadsPerPage => 25,
            self::PostsPerPage => 20,
            self::MaxMessageLength => 50000,
            self::FloodSeconds => 10,
            self::EditTimeLimitMinutes => 0,
            self::EditHistoryDays => 0,
            self::NewMemberModeratedPosts => 0,
            self::NewMemberMaxLinks => 3,
            self::MediaEmbeds => implode("\n", array_keys(EmbedSites::NAMES)),
            self::PeertubeServers => '',
            // Thread events ("locked this thread") name who made the change; off: "A moderator".
            self::ThreadEventNames => true,
            // proxy: fetched and served by the board; consent: loaded from their site once a reader agrees; links: links only.
            self::ExternalImages => 'proxy',
            self::LinkPreviews => 'board',
            self::LinkPreviewExceptions => '',
            self::MailExcerpts => true,
            self::MissedMailDays => 30,
            self::PushNotifications => true,
            self::StartPage => 'forums',
            self::FeaturedOnIndex => 3,
            self::BackgroundTone => 'warm',
            self::Corners => 'standard',
            self::LogoWithTitle => false,
            self::AccentColour, self::CustomCss, self::ThemeStylesheet, self::CustomStylesheet, self::Logo, self::LogoDark, self::SiteIcon => '',
            self::MaxTagsPerThread => 5,
            self::FilteredWords => '',
            self::FilteredWordsAction => 'moderate',
            self::SpamCleanerMaxMessages => 30,
            self::ReportHoldThreshold => 0,
            self::ReportHoldMinMessages => 10,
            self::ReportHoldMinDays => 7,
            self::BlockedEmailDomains => '',
            self::RegistrationCheck => 'proof_of_work',
            self::RegistrationQuestion => '',
            self::RegistrationAnswers => '',
            self::StaffTwoStep => false,
            // Days a member waits between changes of their own name (0: no wait).
            self::UsernameChangeDays => 30,
            self::ConfirmationMinutes => 15,
            // Days a name given up stays reserved for its former holder (0: free at once).
            self::FormerNameDays => 30,
            // Accepted solutions in a forum's question threads that make a member an expert there (0: no experts).
            self::ExpertMinSolutions => 5,
            // Only answers from this many days count (0: all of them).
            self::ExpertWindowDays => 365,
            // Helpful votes that count as one solution (0: votes don't count).
            self::ExpertVotesPerSolution => 10,
            self::MaxAttachmentKilobytes => 8192,
            self::MaxImageSide => 2560,
            self::AttachmentExtensions => 'jpg jpeg png gif webp pdf txt zip',
            self::MaxAttachmentsPerPost => 10,
            self::AccountDeletionDays => 14,
            self::DeletedMemberContent => 'anonymize',
            self::IpRetentionDays => 365,
            self::ContactForm => 'everyone',
            self::ContactRetentionDays => 90,
            self::MailLogDays => 30,
            self::PhraseVersion => '',
            self::OnlineWindowMinutes => 15,
            self::ReadMarkingDays => 30,
            self::GuestCacheSeconds => 60,
            // Off: it sends the board's public addresses to a search engine service.
            self::IndexNow => false,
        };
    }

    /**
     * A list with one entry per line: saved one trimmed entry per line, and
     * compared entry by entry in the admin log.
     */
    public function isList(): bool
    {
        return in_array($this, [self::ReservedUsernames, self::BlockedEmailDomains, self::FilteredWords, self::RegistrationAnswers, self::MediaEmbeds, self::PeertubeServers, self::LinkPreviewExceptions], true);
    }

    public function type(): SettingType
    {
        return match (true) {
            is_bool($this->default()) => SettingType::Boolean,
            is_int($this->default()) => SettingType::Integer,
            $this === self::MediaEmbeds => SettingType::Choices,
            in_array($this, [self::BoardClosedMessage, self::ReservedUsernames, self::BoardDescription, self::BlockedEmailDomains, self::FilteredWords, self::RegistrationAnswers, self::PeertubeServers, self::LinkPreviewExceptions, self::CustomCss], true) => SettingType::Text,
            default => SettingType::String,
        };
    }

    public function group(): string
    {
        return match ($this) {
            self::BoardTitle, self::BoardDescription, self::ContactEmail,
            self::DefaultLocale, self::DetectBrowserLanguage, self::DefaultTimezone, self::MailExcerpts, self::MissedMailDays, self::PushNotifications, self::StartPage, self::FeaturedOnIndex => 'board',
            self::BoardClosed, self::BoardClosedMessage, self::BoardReopensAt => 'maintenance',
            self::DefaultTheme, self::AccentColour, self::BackgroundTone, self::Corners, self::CustomCss, self::ThemeStylesheet,
            self::CustomStylesheet, self::Logo, self::LogoDark, self::LogoWithTitle, self::SiteIcon => 'appearance',
            self::RegistrationMode, self::InvitationLimit, self::WriteFirst, self::EmailVerification, self::ApproveRegistrations,
            self::UsernameMinLength, self::UsernameMaxLength, self::ReservedUsernames, self::BlockedEmailDomains,
            self::RegistrationCheck, self::RegistrationQuestion, self::RegistrationAnswers, self::UnconfirmedAccountDays => 'registration',
            self::StaffTwoStep, self::ConfirmationMinutes, self::UsernameChangeDays, self::FormerNameDays => 'accounts',
            self::ThreadsPerPage, self::PostsPerPage, self::MaxMessageLength, self::FloodSeconds,
            self::EditTimeLimitMinutes, self::EditHistoryDays, self::NewMemberModeratedPosts, self::NewMemberMaxLinks,
            self::MediaEmbeds, self::PeertubeServers, self::ExternalImages, self::LinkPreviews, self::LinkPreviewExceptions, self::MaxTagsPerThread, self::ThreadEventNames, self::FilteredWords, self::FilteredWordsAction, self::SpamCleanerMaxMessages,
            self::ReportHoldThreshold, self::ReportHoldMinMessages, self::ReportHoldMinDays => 'posting',
            self::ExpertMinSolutions, self::ExpertWindowDays, self::ExpertVotesPerSolution => 'questions',
            self::MaxAttachmentKilobytes, self::MaxImageSide, self::AttachmentExtensions, self::MaxAttachmentsPerPost => 'attachments',
            self::AccountDeletionDays, self::DeletedMemberContent, self::IpRetentionDays, self::MailLogDays => 'privacy',
            self::OnlineWindowMinutes, self::ReadMarkingDays, self::GuestCacheSeconds => 'performance',
            self::IndexNow => 'search_engines',
            self::ContactForm, self::ContactRetentionDays => 'contact',
            self::PhraseVersion => 'phrases',
        };
    }

    /**
     * Inclusive bounds for integer settings.
     *
     * @return array{0: int, 1: int}|null
     */
    public function range(): ?array
    {
        return match ($this) {
            self::UsernameMinLength => [1, 20],
            self::UsernameMaxLength => [3, 50],
            self::ThreadsPerPage => [5, 100],
            self::PostsPerPage => [5, 100],
            self::MaxMessageLength => [100, 500_000],
            self::FloodSeconds => [0, 3600],
            self::EditTimeLimitMinutes => [0, 525_600],
            self::EditHistoryDays => [0, 3650],
            self::NewMemberModeratedPosts => [0, 100],
            self::NewMemberMaxLinks => [0, 100],
            self::MaxTagsPerThread => [0, 20],
            self::SpamCleanerMaxMessages => [0, 100_000],
            self::ReportHoldThreshold => [0, 100],
            self::UnconfirmedAccountDays => [0, 3650],
            self::InvitationLimit => [0, 1000],
            self::ReportHoldMinMessages => [0, 100_000],
            self::ReportHoldMinDays => [0, 3650],
            self::ExpertMinSolutions, self::ExpertVotesPerSolution => [0, 1000],
            self::ExpertWindowDays => [0, 3650],
            self::MaxAttachmentKilobytes => [16, 1_048_576],
            self::MaxImageSide => [0, 10_000],
            self::MaxAttachmentsPerPost => [0, 100],
            self::AccountDeletionDays => [0, 90],
            self::UsernameChangeDays, self::FormerNameDays => [0, 3650],
            self::ConfirmationMinutes => [5, 120],
            self::IpRetentionDays => [0, 3650],
            self::ContactRetentionDays => [0, 3650],
            self::MailLogDays => [7, 365],
            self::MissedMailDays => [0, 365],
            self::OnlineWindowMinutes => [1, 1440],
            self::ReadMarkingDays => [1, 365],
            self::GuestCacheSeconds => [0, 3600],
            self::FeaturedOnIndex => [0, 12],
            self::BoardReopensAt => [0, 4_102_444_800],
            default => null,
        };
    }

    /**
     * @return list<string>|null allowed values for settings that are one or several of them
     */
    public function choices(): ?array
    {
        return match ($this) {
            self::DefaultTheme => ['auto', 'light', 'dark'],
            self::StartPage => ['forums', 'latest', 'featured'],
            self::RegistrationMode => array_map(static fn (\Inferno\User\RegistrationMode $m): string => $m->value, \Inferno\User\RegistrationMode::cases()),
            self::BackgroundTone => array_map(static fn (\Inferno\Appearance\SurfaceTone $t): string => $t->value, \Inferno\Appearance\SurfaceTone::cases()),
            self::Corners => array_map(static fn (\Inferno\Appearance\CornerStyle $c): string => $c->value, \Inferno\Appearance\CornerStyle::cases()),
            self::FilteredWordsAction => ['moderate', 'reject'],
            self::DeletedMemberContent => ['anonymize', 'remove'],
            self::RegistrationCheck => ['proof_of_work', 'off'],
            self::ExternalImages => ['proxy', 'consent', 'links'],
            self::MediaEmbeds => array_keys(EmbedSites::NAMES),
            self::LinkPreviews => ['off', 'board', 'text', 'pictures'],
            self::ContactForm => \Inferno\Contact\ContactService::MODES,
            default => null,
        };
    }
}
