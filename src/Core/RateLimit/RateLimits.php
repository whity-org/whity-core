<?php

declare(strict_types=1);

namespace Whity\Core\RateLimit;

use Whity\Core\Form\FormUploadPolicy;

/**
 * Every limit a handler counts against a key, in one list (merge map
 * plumbing, WHIT-1158). Each is a keyed {@see RateLimitRule}: its name, how
 * many, and over how long. The handler builds the key (an address, an email,
 * a form) and calls `take`, `hit`, `blocked` or `record`; the answer over the
 * limit is always {@see RateLimited}.
 *
 * The request-wide limits (per address, per workspace, per person, the whole
 * platform) stay on the middleware ({@see RateLimitMiddleware}). Sign-in
 * ({@see \Whity\Auth\LoginThrottleService}), signing
 * ({@see \Whity\Core\Document\Signing\SigningAttemptLimiter}) and MCP keep their
 * own lockout rules on top, as the merge map decided.
 */
final class RateLimits
{
    private const MINUTE = 60;
    private const HOUR = 3600;
    private const DAY = 86400;

    private function __construct()
    {
    }

    /** Checking a document's QR code, per address. */
    public static function documentVerificationPerAddress(): RateLimitRule
    {
        return RateLimitRule::keyed('document_verification.address', 60, self::HOUR);
    }

    /**
     * Typing a referral code at the counter, per person (WHIT-1551): enough for
     * a busy day, too few to guess codes with.
     */
    public static function referralCodePerPerson(): RateLimitRule
    {
        return RateLimitRule::keyed('referral_code.person', 60, self::HOUR);
    }

    /** A customer's file of everything about them across vendors (WHIT-1593): heavy, and rarely needed twice. */
    public static function customerExportPerPerson(): RateLimitRule
    {
        return RateLimitRule::keyed('customer_export.person', 10, self::HOUR);
    }

    /** Opening a customer's referral link, per client address (WHIT-1551). */
    public static function referralOpenPerAddress(): RateLimitRule
    {
        return RateLimitRule::keyed('referral_open.address', 30, self::HOUR);
    }

    /** Wrong codes for connecting a printing computer (WHIT-2155), three ways: per address, per workspace, and in all, the last far above what a few addresses can use up for everyone. */
    public static function runnerCodePerAddress(): RateLimitRule
    {
        return RateLimitRule::keyed('runner_code.address', 10, 10 * self::MINUTE);
    }

    public static function runnerCodePerWorkspace(): RateLimitRule
    {
        return RateLimitRule::keyed('runner_code.workspace', 20, 10 * self::MINUTE);
    }

    public static function runnerCodeAltogether(): RateLimitRule
    {
        return RateLimitRule::keyed('runner_code.all', 1000, 10 * self::MINUTE);
    }

    /** Prints one person asks for (WHIT-2155): a busy counter, not a loop. */
    public static function printsPerPerson(): RateLimitRule
    {
        return RateLimitRule::keyed('prints.person', 60, self::MINUTE);
    }

    /** Redeeming a device activation code, per client address (WHIT-1248). */
    public static function licensingRedeemPerAddress(): RateLimitRule
    {
        return RateLimitRule::keyed('licensing_redeem.address', 30, self::HOUR);
    }

    /** Asking for a verification email, per address asked about. */
    public static function emailVerificationPerEmail(): RateLimitRule
    {
        return RateLimitRule::keyed('email_verification.email', 5, self::HOUR);
    }

    /** Asking for a verification email, per client address. */
    public static function emailVerificationPerAddress(): RateLimitRule
    {
        return RateLimitRule::keyed('email_verification.address', 20, self::HOUR);
    }

    /**
     * Confirming an email address with its link, per client address (#2190).
     * Each failed try writes an audit row, so the global limit alone let one
     * address add millions of rows a day.
     */
    public static function emailVerificationConfirmPerAddress(): RateLimitRule
    {
        return RateLimitRule::keyed('email_verification.confirm_address', 30, self::HOUR);
    }

    /** Sending one of my own email addresses its verification link again. */
    public static function meEmailsResend(): RateLimitRule
    {
        return RateLimitRule::keyed('me_emails.resend', 5, self::HOUR);
    }

    /** Asking for a password reset link, per email. */
    public static function passwordResetPerEmail(): RateLimitRule
    {
        return RateLimitRule::keyed('password_reset.email', 5, self::HOUR);
    }

    /** Asking for a password reset link, per client address. */
    public static function passwordResetPerAddress(): RateLimitRule
    {
        return RateLimitRule::keyed('password_reset.address', 20, self::HOUR);
    }

    /** Asking to recover two-step sign-in, per email. */
    public static function twoFactorRecoveryPerEmail(): RateLimitRule
    {
        return RateLimitRule::keyed('two_factor_recovery.email', 5, self::HOUR);
    }

    /** Asking to recover two-step sign-in, per client address. */
    public static function twoFactorRecoveryPerAddress(): RateLimitRule
    {
        return RateLimitRule::keyed('two_factor_recovery.address', 20, self::HOUR);
    }

    /** Confirming a two-step recovery request with its link, per client address (#2190). */
    public static function twoFactorRecoveryConfirmPerAddress(): RateLimitRule
    {
        return RateLimitRule::keyed('two_factor_recovery.confirm_address', 30, self::HOUR);
    }

    /** Opening or accepting an invitation link, per address. */
    public static function invitationAcceptPerAddress(): RateLimitRule
    {
        return RateLimitRule::keyed('invitation_accept.address', 30, self::HOUR);
    }

    /**
     * An invitation page saying it was opened, per address. Higher than accepting:
     * a whole university can share one address, and every answer is the same, so
     * trying many tokens tells nobody anything (WHIT-2025).
     */
    public static function invitationOpenedPerAddress(): RateLimitRule
    {
        return RateLimitRule::keyed('invitation_opened.address', 300, self::HOUR);
    }

    /** Admin invitations sent from one workspace. */
    public static function invitationsPerWorkspace(): RateLimitRule
    {
        return RateLimitRule::keyed('invitations.workspace', 100, self::HOUR);
    }

    /** Admin invitations sent by one person. */
    public static function invitationsPerPerson(): RateLimitRule
    {
        return RateLimitRule::keyed('invitations.person', 50, self::HOUR);
    }

    /** Lists of addresses one person has checked before inviting; each holds at most 50. */
    public static function invitationChecksPerPerson(): RateLimitRule
    {
        return RateLimitRule::keyed('invitations.check', 30, self::HOUR);
    }

    /** Addresses looked up before a person is asked to approve inviting them: room for a list of 50, put right twice (WHIT-2341). */
    public static function invitationAsksPerPerson(): RateLimitRule
    {
        return RateLimitRule::keyed('invitations.ask', 150, self::HOUR);
    }

    /** Team invitations sent by one person in a workspace, per hour. */
    public static function teamInvitationsPerInviterHour(): RateLimitRule
    {
        return RateLimitRule::keyed('team_invitations.inviter_hour', 10, self::HOUR);
    }

    /** Team invitations sent by one person in a workspace, per day. */
    public static function teamInvitationsPerInviterDay(): RateLimitRule
    {
        return RateLimitRule::keyed('team_invitations.inviter_day', 30, self::DAY);
    }

    /** Team invitations sent from one workspace. */
    public static function teamInvitationsPerWorkspace(): RateLimitRule
    {
        return RateLimitRule::keyed('team_invitations.workspace', 100, self::HOUR);
    }

    /** Workspaces a platform invites to sell on it (WHIT-1519). */
    public static function platformInvitationsPerWorkspace(): RateLimitRule
    {
        return RateLimitRule::keyed('platform.invitations', 50, self::DAY);
    }

    /** Applying to a platform, per person (WHIT-1519). */
    public static function platformApplyPerPerson(): RateLimitRule
    {
        return RateLimitRule::keyed('platform.apply', 20, self::HOUR);
    }

    /**
     * Files sent with an application to a platform, per person (WHIT-1519): room
     * for what its form asks, as for a public form.
     */
    public static function platformUploadPerPerson(int $filesAsked = 1): RateLimitRule
    {
        return RateLimitRule::keyed('platform.upload', FormUploadPolicy::roomFor($filesAsked, 20, 200), self::HOUR);
    }

    /** Paying for a plan on a platform and asking the provider about it, per person (WHIT-1519). */
    public static function platformPaymentPerPerson(): RateLimitRule
    {
        return RateLimitRule::keyed('platform.payment', 30, self::HOUR);
    }

    /** Opening a platform's public page, per address (WHIT-1519). */
    public static function publicPlatformPerAddress(): RateLimitRule
    {
        return RateLimitRule::keyed('public_platform.page', 240, self::HOUR);
    }

    /**
     * Signed-in uploads to one form, per person: room for what that form asks
     * (WHIT-2078). {@see formUploadsPerPerson()} bounds all forms together.
     */
    public static function formUploadsPerPersonAndForm(int $filesAsked = 1): RateLimitRule
    {
        return RateLimitRule::keyed('form_uploads.person_form', FormUploadPolicy::roomFor($filesAsked, 120, 300), self::HOUR);
    }

    /**
     * Signed-in form uploads, per person, over every form;
     * {@see formUploadsPerPersonDaily()} bounds the storage one person can fill in
     * a day.
     */
    public static function formUploadsPerPerson(): RateLimitRule
    {
        return RateLimitRule::keyed('form_uploads.person', 300, self::HOUR);
    }

    /** Signed-in form uploads, per person, over a day. */
    public static function formUploadsPerPersonDaily(): RateLimitRule
    {
        return RateLimitRule::keyed('form_uploads.person_daily', 400, self::DAY);
    }

    /** Form uploads by a service principal, per workspace: scripted callers keep the old limit. */
    public static function formUploadsPerPrincipal(): RateLimitRule
    {
        return RateLimitRule::keyed('form_uploads.principal', 20, self::HOUR);
    }

    /** Provider webhooks delivering inbound messages, per address. */
    public static function inboundMessagesPerAddress(): RateLimitRule
    {
        return RateLimitRule::keyed('inbound_messages.address', 120, self::MINUTE);
    }

    /** Phones fetching loyalty cards, per address. A shop's Wi-Fi or a mobile network is one address for many of them. */
    public static function walletCardsPerAddress(): RateLimitRule
    {
        return RateLimitRule::keyed('wallet_cards.address', 600, self::MINUTE);
    }

    /** Opening a public booking page, per address. */
    public static function publicBookingInfoPerAddress(): RateLimitRule
    {
        return RateLimitRule::keyed('public_booking.info', 120, self::HOUR);
    }

    /**
     * Asking which sites may show a booking page, per address. Its own count,
     * so opening booking pages never uses it up. High, because the web app asks
     * for its visitors, as itself when it can't tell their addresses.
     */
    public static function publicBookingEmbedPerAddress(): RateLimitRule
    {
        return RateLimitRule::keyed('public_booking.embed', 6000, self::HOUR);
    }

    /** Reading free times on a booking page, per address. */
    public static function publicBookingSlotsPerAddress(): RateLimitRule
    {
        return RateLimitRule::keyed('public_booking.slots', 240, self::HOUR);
    }

    /** Reading one's own customer area, per person or address (WHIT-1416, CA.10). */
    public static function customerAreaReadPerPerson(): RateLimitRule
    {
        return RateLimitRule::keyed('customer_area.read', 600, self::HOUR);
    }

    /** Acting in one's own customer area (join, move, cancel, answer, write), per person (WHIT-1416). */
    public static function customerAreaWritePerPerson(): RateLimitRule
    {
        return RateLimitRule::keyed('customer_area.write', 60, self::HOUR);
    }

    /** A customer getting new codes for their loyalty cards in one workspace (WHIT-1988): rarely needed twice. */
    public static function loyaltyNewCodePerPerson(): RateLimitRule
    {
        return RateLimitRule::keyed('loyalty_new_code.person', 3, self::DAY);
    }

    /** Private chats in one's own customer area, per person (WHIT-1745): an open chat asks four times a minute. */
    public static function customerAreaPrivateChatsPerPerson(): RateLimitRule
    {
        return RateLimitRule::keyed('customer_area.private_chats', 1800, self::HOUR);
    }

    /** Apps saying a message was shown or tapped, per client address (WHIT-1605). An office's phones share one. */
    public static function appMessageCountsPerAddress(): RateLimitRule
    {
        return RateLimitRule::keyed('app_messages.address', 300, self::HOUR);
    }

    /** Errors a browser reports about itself, per address and for the whole installation (WHIT-1765). */
    public static function browserErrorsPerAddress(): RateLimitRule
    {
        return RateLimitRule::keyed('browser_errors.address', 30, self::HOUR);
    }

    public static function browserErrorsAltogether(): RateLimitRule
    {
        return RateLimitRule::keyed('browser_errors.all', 600, self::HOUR);
    }

    /** Stopping reminders from an email's link, per address (WHIT-1762). */
    public static function formReminderStopPerAddress(): RateLimitRule
    {
        return RateLimitRule::keyed('form_reminder.stop', 60, self::HOUR);
    }

    /** Opening a customer's quote link, per address (WHIT-1321). */
    public static function publicQuoteViewPerAddress(): RateLimitRule
    {
        return RateLimitRule::keyed('public_quote.view', 120, self::HOUR);
    }

    /** Accepting or declining a quote online, per address (WHIT-1321). */
    public static function publicQuoteAnswerPerAddress(): RateLimitRule
    {
        return RateLimitRule::keyed('public_quote.answer', 20, self::HOUR);
    }

    /** Opening a workspace's menu page, per address (WHIT-1520). */
    public static function publicMenuPerAddress(): RateLimitRule
    {
        return RateLimitRule::keyed('public_menu.page', 240, self::HOUR);
    }

    /** The photos on it, per address: a long menu has many, and a café's guests share one address. */
    public static function publicMenuPhotosPerAddress(): RateLimitRule
    {
        return RateLimitRule::keyed('public_menu.photo', 6000, self::HOUR);
    }

    /** Making a public booking, per address. */
    public static function publicBookingBookPerAddress(): RateLimitRule
    {
        return RateLimitRule::keyed('public_booking.book', 10, self::HOUR);
    }

    /** Using a booking's manage link, per address. */
    public static function publicBookingManagePerAddress(): RateLimitRule
    {
        return RateLimitRule::keyed('public_booking.manage', 60, self::HOUR);
    }

    /** Reading a calendar feed, per address. */
    public static function publicBookingFeedPerAddress(): RateLimitRule
    {
        return RateLimitRule::keyed('public_booking.feed', 120, self::HOUR);
    }

    /** What one program posts to a channel's webhook (WHIT-1501). */
    public static function chatWebhook(): RateLimitRule
    {
        return RateLimitRule::keyed('chat_webhook', 60, self::MINUTE);
    }

    /** Public bookings made in one workspace a day; counted only when a booking is made. */
    public static function publicBookingPerWorkspaceDay(): RateLimitRule
    {
        return RateLimitRule::keyed('public_booking.workspace_day', 200, self::DAY);
    }

    /** People joining one workspace's waitlist on its page a day; counted only when somebody joined. */
    public static function publicWaitlistPerWorkspaceDay(): RateLimitRule
    {
        return RateLimitRule::keyed('public_waitlist.workspace_day', 200, self::DAY);
    }

    /** Starting a website chat, per address. */
    public static function publicChatStartPerAddress(): RateLimitRule
    {
        return RateLimitRule::keyed('public_chat.start_address', 5, self::HOUR);
    }

    /** Messages sent by one chat visitor. */
    public static function publicChatSendPerVisitor(): RateLimitRule
    {
        return RateLimitRule::keyed('public_chat.send', 30, 10 * self::MINUTE);
    }

    /** Chats started and messages sent in one workspace. */
    public static function publicChatPerWorkspace(): RateLimitRule
    {
        return RateLimitRule::keyed('public_chat.workspace', 600, self::HOUR);
    }

    /** Checks for new messages by one chat visitor. */
    public static function publicChatPollPerVisitor(): RateLimitRule
    {
        return RateLimitRule::keyed('public_chat.poll', 1500, self::HOUR);
    }

    /** Chats started from one address in a workspace in the last day; counted from the chats themselves. */
    public static function publicChatOpenPerAddress(): RateLimitRule
    {
        return RateLimitRule::keyed('public_chat.open_per_address', 3, self::DAY);
    }

    /** The website contact form, per address. */
    public static function publicContactPerAddress(): RateLimitRule
    {
        return RateLimitRule::keyed('public_contact.address', 5, self::HOUR);
    }

    /** The website contact form, shared by everyone with no address. */
    public static function publicContactPerUnknownAddress(): RateLimitRule
    {
        return RateLimitRule::keyed('public_contact.unknown_address', 30, self::HOUR);
    }

    /** The website contact form, everyone together. */
    public static function publicContactPerForm(): RateLimitRule
    {
        return RateLimitRule::keyed('public_contact.form', 200, self::HOUR);
    }

    /** Opening a public form, per address. */
    public static function publicFormRenderPerAddress(): RateLimitRule
    {
        return RateLimitRule::keyed('public_forms.render', 120, self::HOUR);
    }

    /** Submitting a public form, per address. */
    public static function publicFormSubmitPerAddress(): RateLimitRule
    {
        return RateLimitRule::keyed('public_forms.submit', 20, self::HOUR);
    }

    /*
     * Uploading to a public form (WHIT-2078). Counting files alone stopped an honest
     * applicant at the tenth, while one question can ask for twenty. So the number of
     * files follows what the form asks for, and what one address can store is bounded
     * in bytes: 300 MiB an hour, and 1,200 MiB a day, which is what ten files of
     * 5 MiB an hour came to. {@see \Whity\Core\Form\PublicUploadAllowance} counts them.
     */

    /** Tries to upload to any public form, real or not, per address: counted before the link is looked at. */
    public static function publicFormUploadPerAddress(): RateLimitRule
    {
        return RateLimitRule::keyed('public_forms.upload', 300, self::HOUR);
    }

    /** Uploads to one public form, per address: room for what that form asks. */
    public static function publicFormUploadPerAddressAndForm(int $filesAsked = 1): RateLimitRule
    {
        return RateLimitRule::keyed('public_forms.upload_address_form', FormUploadPolicy::roomFor($filesAsked, 20, 200), self::HOUR);
    }

    /** KiB one address may store through every public form, an hour. */
    public static function publicFormUploadSizePerAddress(): RateLimitRule
    {
        return RateLimitRule::keyed('public_forms.upload_size', 300 * 1024, self::HOUR);
    }

    /** KiB one address may store through every public form, a day. */
    public static function publicFormUploadSizePerAddressDaily(): RateLimitRule
    {
        return RateLimitRule::keyed('public_forms.upload_size_daily', 1200 * 1024, self::DAY);
    }

    /** Files from one address that no sent form has used yet; sending a form frees its own. */
    public static function publicFormFilesWaitingPerAddress(): RateLimitRule
    {
        return RateLimitRule::keyed('public_forms.files_waiting', 240, self::DAY);
    }

    /**
     * Reports from pages open on a form that tests the guided way, per address
     * (WHIT-1707). About one a minute per person, and an office shares one address.
     */
    public static function publicFormGuidedPerAddress(): RateLimitRule
    {
        return RateLimitRule::keyed('public_forms.guided', 1200, self::HOUR);
    }

    /** New visitors one public form's test takes in, from every address. */
    public static function publicFormGuidedPerForm(): RateLimitRule
    {
        return RateLimitRule::keyed('public_forms.guided_form', 1000, self::HOUR);
    }

    /** Submissions to one public form from every address. */
    public static function publicFormSubmitPerForm(): RateLimitRule
    {
        return RateLimitRule::keyed('public_forms.submit_form', 300, self::HOUR);
    }

    /** Uploads to one public form from every address: ten addresses' worth, and never under 400. */
    public static function publicFormUploadPerForm(int $filesAsked = 1): RateLimitRule
    {
        return RateLimitRule::keyed('public_forms.upload_form', max(400, 10 * FormUploadPolicy::roomFor($filesAsked, 20, 200)), self::HOUR);
    }

    /** KiB one public form takes from every address, an hour. */
    public static function publicFormUploadSizePerForm(): RateLimitRule
    {
        return RateLimitRule::keyed('public_forms.upload_form_size', 4000 * 1024, self::HOUR);
    }

    /** Self-registration (`POST /register`), per address (READINESS CE-8). */
    public static function registerPerAddress(): RateLimitRule
    {
        return RateLimitRule::keyed('register.address', 10, self::HOUR);
    }

    /** Self-registration, per email address (CE-8). */
    public static function registerPerEmail(): RateLimitRule
    {
        return RateLimitRule::keyed('register.email', 3, self::HOUR);
    }

    /** Opening a workspace's sign-up page, per address. */
    public static function publicSignupInfoPerAddress(): RateLimitRule
    {
        return RateLimitRule::keyed('public_signup.info', 120, self::HOUR);
    }

    /** Tests and second sends a person asks for on one outgoing webhook (WHIT-1505). */
    public static function webhookByHand(): RateLimitRule
    {
        return RateLimitRule::keyed('webhook.by_hand', 20, self::MINUTE);
    }

    /** Asking to sign up, per address. */
    public static function publicSignupRequestPerAddress(): RateLimitRule
    {
        return RateLimitRule::keyed('public_signup.request_address', 10, self::HOUR);
    }

    /** Asking to sign up, per email and workspace; over it the answer is the same 202. */
    public static function publicSignupRequestPerEmail(): RateLimitRule
    {
        return RateLimitRule::keyed('public_signup.request_email', 3, self::HOUR);
    }

    /** Sign-up requests to one workspace. */
    public static function publicSignupRequestPerWorkspace(): RateLimitRule
    {
        return RateLimitRule::keyed('public_signup.request_workspace', 300, self::HOUR);
    }

    /** Opening or finishing a sign-up link, per address. */
    public static function publicSignupConfirmPerAddress(): RateLimitRule
    {
        return RateLimitRule::keyed('public_signup.confirm_address', 30, self::HOUR);
    }

    /**
     * Asking for an emailed sign-in code (WHIT-1617), per network address. A
     * campus or an office often shares one, so it is wide; the limits per
     * email and per workspace are the tight ones.
     */
    public static function emailCodePerAddress(): RateLimitRule
    {
        return RateLimitRule::keyed('email_code.address', 100, self::HOUR);
    }

    /** Emailed sign-in codes to one address. */
    public static function emailCodePerEmail(): RateLimitRule
    {
        return RateLimitRule::keyed('email_code.email', 6, self::HOUR);
    }

    /** Emailed sign-in codes asked for from one workspace's forms. */
    public static function emailCodePerWorkspace(): RateLimitRule
    {
        return RateLimitRule::keyed('email_code.workspace', 500, self::HOUR);
    }

    /** Asking whether a code's email came back: a waiting page asks about ten times. */
    public static function emailCodeReturnedPerAddress(): RateLimitRule
    {
        return RateLimitRule::keyed('email_code.returned_address', 1500, self::HOUR);
    }

    /** Trying emailed sign-in codes, per network address. */
    public static function emailCodeVerifyPerAddress(): RateLimitRule
    {
        return RateLimitRule::keyed('email_code.verify_address', 200, self::HOUR);
    }

    /** Submitting a plugin's public form, per address and form. */
    public static function pluginFormPerAddress(): RateLimitRule
    {
        return RateLimitRule::keyed('plugin_form.address', 20, self::HOUR);
    }

    /** Submissions to one plugin form in a workspace from every address. */
    public static function pluginFormPerForm(): RateLimitRule
    {
        return RateLimitRule::keyed('plugin_form.form', 300, self::HOUR);
    }

    /** Plugin form preflights and the bot-check config, per address. */
    public static function pluginFormReadPerAddress(): RateLimitRule
    {
        return RateLimitRule::keyed('plugin_form.read_address', 120, self::HOUR);
    }

    /** A plugin's public read, per address and read. */
    public static function pluginReadPerAddress(): RateLimitRule
    {
        return RateLimitRule::keyed('plugin_read.address', 600, self::HOUR);
    }

    /** A plugin's public read in a workspace from every address. */
    public static function pluginReadPerRead(): RateLimitRule
    {
        return RateLimitRule::keyed('plugin_read.read', 6000, self::HOUR);
    }

    /**
     * Calls to one workspace webhook from one address (WHIT-1579). High, since a
     * provider calls every workspace's address from the same few servers.
     */
    public static function pluginWebhookPerAddress(): RateLimitRule
    {
        return RateLimitRule::keyed('plugin_webhook.address', 12000, self::HOUR);
    }

    /** Calls to one plugin webhook in a workspace from every address (WHIT-1579). */
    public static function pluginWebhookPerWebhook(): RateLimitRule
    {
        return RateLimitRule::keyed('plugin_webhook.webhook', 6000, self::HOUR);
    }

    /**
     * Calls to one plugin's sign-in exchange from one address, a minute
     * (WHIT-1810). The plugin declares the number, up to this one.
     */
    public static function pluginSignInPerAddress(int $limit = \Whity\Core\Plugin\PluginPublicRoutes::TOKEN_MAX_PER_MINUTE): RateLimitRule
    {
        return RateLimitRule::keyed('plugin_sign_in.address', $limit, self::MINUTE);
    }

    /** Pages Whity looks at for the links in one workspace's chats (WHIT-1502); past it, a link shows without a preview. */
    public static function chatLinkPreview(): RateLimitRule
    {
        return RateLimitRule::keyed('chat.link_preview', 300, self::HOUR);
    }

    /** Problem reports from public pages, per address (WHIT-2180). */
    public static function publicProblemReportsPerAddress(): RateLimitRule
    {
        return RateLimitRule::keyed('problem_report.address', 10, self::HOUR);
    }

    /** Problem reports from one workspace's public pages, a day, from every address (WHIT-2180). */
    public static function publicProblemReportsPerWorkspaceDay(): RateLimitRule
    {
        return RateLimitRule::keyed('problem_report.workspace_day', 200, self::DAY);
    }

    /** Problem reports, and messages in them, from one signed-in person (WHIT-2180). */
    public static function problemReportsPerPerson(): RateLimitRule
    {
        return RateLimitRule::keyed('problem_report.person', 30, self::HOUR);
    }

    /** Empty answers for one phone or computer that found no place to wait; past it, it is told to pause (WHIT-2079). */
    public static function remoteWithoutAPlace(): RateLimitRule
    {
        return RateLimitRule::keyed('remote.no_place', 1, 2);
    }
}
