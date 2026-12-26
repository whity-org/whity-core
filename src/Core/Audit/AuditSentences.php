<?php

declare(strict_types=1);

namespace Whity\Core\Audit;

/**
 * What an audit action says in words, and which area it belongs to (W.4).
 *
 * A template names its people with `{actor}` and `{target}`, so a client can
 * set them in bold and a CSV can print them plain. An action this table doesn't
 * know (a plugin's own event) reads as the actor and the action's words; it is
 * never dropped from the trail.
 */
final class AuditSentences
{
    public const AREAS = ['security', 'people', 'documents', 'agents', 'plugins', 'billing', 'workspace', 'other'];

    /**
     * @i18n-keys admin
     *   audit.actor.agent = An agent
     *   audit.actor.agentFor = {agent} for {person}
     *   audit.actor.plugin = A plugin
     *   audit.actor.someone = Someone
     *   audit.actor.system = Whity
     *   audit.area.agents = AI and agents
     *   audit.area.billing = Billing
     *   audit.area.documents = Documents
     *   audit.area.other = Other
     *   audit.area.people = People
     *   audit.area.plugins = Plugins
     *   audit.area.security = Sign-in and security
     *   audit.area.workspace = Workspace
     *   audit.csv.agent = Agent
     *   audit.csv.area = Area
     *   audit.csv.code = Event code
     *   audit.csv.how = How
     *   audit.csv.ip = IP address
     *   audit.csv.targetId = Target id
     *   audit.csv.targetType = Target type
     *   audit.csv.what = What happened
     *   audit.csv.when = When (UTC)
     *   audit.csv.who = Who
     *   audit.csv.workspace = Workspace
     *   audit.fallback = {actor}: {what}
     *   audit.how.agent = Through a connected agent
     *   audit.how.api_key = Through an API key
     *   audit.how.cli = From the command line
     *   audit.how.job = By a scheduled job
     *   audit.sentence.agent_action_ran = {actor} did: {target}
     *   audit.sentence.agent_action_undone = {actor} undid an action by {target}
     *   audit.sentence.agent_assignment_created = {actor} assigned agent {target}
     *   audit.sentence.agent_assignment_grant_changed = {actor} changed what agent {target} may do
     *   audit.sentence.agent_assignment_revoked = {actor} removed an assignment of agent {target}
     *   audit.sentence.agent_created = {actor} created agent {target}
     *   audit.sentence.agent_credential_issued = {actor} issued a credential for agent {target}
     *   audit.sentence.agent_proposal_approved = {actor} approved a suggestion
     *   audit.sentence.agent_proposal_declined = {actor} declined a suggestion
     *   audit.sentence.agent_updated = {actor} changed agent {target}
     *   audit.sentence.ai_key_removed = {actor} removed an AI provider key
     *   audit.sentence.ai_key_rotated = {actor} replaced an AI provider key
     *   audit.sentence.ai_key_set = {actor} added an AI provider key
     *   audit.sentence.ai_key_sharing_changed = {actor} changed whether workspaces use the operator's AI keys
     *   audit.sentence.api_key_changed = {actor} changed API key {target}
     *   audit.sentence.api_key_created = {actor} made API key {target}
     *   audit.sentence.api_key_revoked = {actor} revoked API key {target}
     *   audit.sentence.api_key_used = {actor} used API key {target}
     *   audit.sentence.audit_exported = {actor} exported the audit log
     *   audit.sentence.auth_2fa_disabled = {actor} turned off two-step sign-in
     *   audit.sentence.auth_2fa_enabled = {actor} turned on two-step sign-in
     *   audit.sentence.calendar_attendance_marked = {actor} marked whether a customer came
     *   audit.sentence.calendar_attendance_reset = {actor} started a customer's count again
     *   audit.sentence.calendar_shared_category_changed = {actor} changed shared calendar category {target}
     *   audit.sentence.calendar_shared_category_created = {actor} added shared calendar category {target}
     *   audit.sentence.calendar_shared_event_changed = {actor} changed {target} in a shared calendar
     *   audit.sentence.calendar_shared_event_created = {actor} added {target} to a shared calendar
     *   audit.sentence.calendar_shared_event_deleted = {actor} removed {target} from a shared calendar
     *   audit.sentence.calendar_sync_event_added = The calendar sync of {target} added an outside event
     *   audit.sentence.calendar_sync_event_changed = The calendar sync of {target} changed an outside event
     *   audit.sentence.calendar_sync_event_removed = The calendar sync of {target} removed an outside event
     *   audit.sentence.calendar_sync_off = The calendar sync of {target} ended
     *   audit.sentence.calendar_sync_on = {target} connected their calendar to an outside one
     *   audit.sentence.calendar_sync_own_cancelled = The calendar sync of {target} cancelled their own event
     *   audit.sentence.calendar_sync_own_changed = The calendar sync of {target} changed their own event
     *   audit.sentence.chat_events_changed = {actor} changed what Whity posts in a channel
     *   audit.sentence.chat_webhook_created = {actor} let a program post to a channel
     *   audit.sentence.chat_webhook_deleted = {actor} stopped a program posting to a channel
     *   audit.sentence.auth_2fa_recovery_approved = {actor} approved a two-step recovery
     *   audit.sentence.auth_2fa_recovery_confirm_failed = A two-step recovery link failed
     *   audit.sentence.auth_2fa_recovery_forced = {actor} reset two-step sign-in for {target}
     *   audit.sentence.auth_2fa_recovery_rejected = {actor} rejected a two-step recovery
     *   audit.sentence.auth_2fa_recovery_requested = {actor} asked to recover two-step sign-in
     *   audit.sentence.auth_2fa_recovery_reset_link_sent = A two-step recovery link was sent
     *   audit.sentence.auth_2fa_recovery_submitted = {actor} sent a two-step recovery for approval
     *   audit.sentence.auth_2fa_recovery_two_factor_cleared = Two-step sign-in was cleared for {target}
     *   audit.sentence.auth_2fa_verify_failure = {actor} entered a wrong two-step code
     *   audit.sentence.auth_2fa_verify_success = {actor} confirmed a two-step code
     *   audit.sentence.auth_device_enrolled = {actor} added a device
     *   audit.sentence.auth_device_revoked = {actor} removed a device
     *   audit.sentence.auth_email_change_requested = {actor} asked to change their sign-in email
     *   audit.sentence.auth_identity_linked = {actor} connected a sign-in account
     *   audit.sentence.auth_identity_provider_created = {actor} added a sign-in provider
     *   audit.sentence.auth_identity_provider_deleted = {actor} removed a sign-in provider
     *   audit.sentence.auth_identity_provider_updated = {actor} changed a sign-in provider
     *   audit.sentence.auth_identity_unlinked = {actor} removed a connected sign-in account
     *   audit.sentence.auth_login_2fa_required = {actor} was asked for a two-step code
     *   audit.sentence.auth_login_failure = {actor} failed to sign in
     *   audit.sentence.auth_login_success = {actor} signed in
     *   audit.sentence.auth_logout = {actor} signed out
     *   audit.sentence.auth_password_changed = {actor} changed their password
     *   audit.sentence.auth_password_reset_admin_requested = {actor} asked for a password reset for {target}
     *   audit.sentence.auth_password_reset_approved = {actor} approved a password reset
     *   audit.sentence.auth_password_reset_awaiting_approval_notified = Approvers were told about a password reset
     *   audit.sentence.auth_password_reset_completed = {actor} reset a password
     *   audit.sentence.auth_password_reset_failed = A password reset failed
     *   audit.sentence.auth_password_reset_rejected = {actor} rejected a password reset
     *   audit.sentence.auth_password_reset_requested = {actor} asked to reset a password
     *   audit.sentence.auth_password_reset_submitted_for_approval = A password reset is waiting for approval
     *   audit.sentence.auth_refresh_failure = {actor} could not stay signed in
     *   audit.sentence.auth_refresh_token_reuse_detected = A used sign-in token was tried again for {actor}, so the session was ended
     *   audit.sentence.auth_refresh_answer_lost = {actor}'s phone missed a sign-in renewal and was given a new one
     *   audit.sentence.auth_session_revoked = {actor} ended a session
     *   audit.sentence.auth_session_revoked_others = {actor} ended their other sessions
     *   audit.sentence.auth_two_factor_policy_enrollment_required = {actor} must set up two-step sign-in
     *   audit.sentence.auth_two_factor_policy_login_refused = {actor} was refused sign-in because two-step sign-in is not set up
     *   audit.sentence.billing_plan_changed = {actor} changed the plan
     *   audit.sentence.documents_comment_reopened = {actor} reopened a comment
     *   audit.sentence.documents_comment_resolved = {actor} resolved a comment
     *   audit.sentence.documents_document_file_added = {actor} added a finished PDF to a document
     *   audit.sentence.documents_document_read_by_plugin = {actor} read a finished document
     *   audit.sentence.documents_document_withdrawn = {actor} withdrew a document
     *   audit.sentence.documents_plugin_reading_off = A plugin can no longer read documents for {target}
     *   audit.sentence.documents_plugin_reading_on = {target} let a plugin read the documents they may see
     *   audit.sentence.documents_suggestion_created = {actor} suggested a change
     *   audit.sentence.email_verification_confirmed = {actor} confirmed an email address
     *   audit.sentence.email_verification_failed = An email confirmation failed
     *   audit.sentence.email_verification_requested = {actor} asked to confirm an email address
     *   audit.sentence.loyalty_balance_corrected = {actor} corrected the loyalty balance of {target}
     *   audit.sentence.loyalty_code_renewed = {actor} got a new code for their loyalty card
     *   audit.sentence.loyalty_entry_undone = {actor} undid a loyalty entry of {target}
     *   audit.sentence.loyalty_name_check_done = {actor} checked a customer's name before a reward
     *   audit.sentence.loyalty_name_check_off = {actor} turned off asking for a customer's name before a reward
     *   audit.sentence.loyalty_name_check_on = {actor} turned on asking for a customer's name before a reward
     *   audit.sentence.loyalty_program_changed = {actor} changed loyalty programme {target}
     *   audit.sentence.loyalty_program_created = {actor} made loyalty programme {target}
     *   audit.sentence.loyalty_reward_changed = {actor} changed loyalty reward {target}
     *   audit.sentence.loyalty_reward_created = {actor} added loyalty reward {target}
     *   audit.sentence.loyalty_referral_approved = {actor} gave the referral perks of {target}
     *   audit.sentence.loyalty_referral_attached = {actor} added who invited {target}
     *   audit.sentence.loyalty_referral_declined = {actor} refused the referral perks of {target}
     *   audit.sentence.loyalty_referrals_changed = {actor} changed how referrals work
     *   audit.sentence.mcp_app_allowed = {actor} let AI app {target} in again
     *   audit.sentence.mcp_app_refused = {actor}: AI app {target} tried again after its access was removed
     *   audit.sentence.mcp_app_revoked = {actor} removed the access of AI app {target}
     *   audit.sentence.mcp_connection_created = {actor} connected an AI app
     *   audit.sentence.mcp_connection_revoked = {actor} disconnected an AI app
     *   audit.sentence.mcp_resources_read = {actor} read data through a connected AI app
     *   audit.sentence.mcp_token_grant_changed = {actor} changed what a connected AI app may do
     *   audit.sentence.mcp_tools_call = {actor} used a tool through a connected AI app
     *   audit.sentence.notification_delivery_failed = {actor}: a notification could not be sent
     *   audit.sentence.notification_delivery_queued = {actor} queued a notification
     *   audit.sentence.notification_delivery_sent = {actor} sent a notification
     *   audit.sentence.ou_created = {actor} created unit {target}
     *   audit.sentence.ou_deleted = {actor} deleted unit {target}
     *   audit.sentence.ou_role_assigned = {actor} gave unit {target} a role
     *   audit.sentence.ou_role_removed = {actor} took a role from unit {target}
     *   audit.sentence.ou_updated = {actor} changed unit {target}
     *   audit.sentence.plan_subscriber_moved = {actor} moved a workspace to another plan
     *   audit.sentence.platform_applied = {actor} applied to sell on {target}
     *   audit.sentence.platform_category_changed = {actor} changed platform category {target}
     *   audit.sentence.platform_category_created = {actor} added platform category {target}
     *   audit.sentence.platform_category_deleted = {actor} deleted platform category {target}
     *   audit.sentence.platform_changed = {actor} changed platform {target}
     *   audit.sentence.platform_created = {actor} started platform {target}
     *   audit.sentence.platform_declined = {actor} declined the invitation of {target}
     *   audit.sentence.platform_invitation_withdrawn = {actor} took back the invitation of {target}
     *   audit.sentence.platform_joined = {actor} joined the platform {target}
     *   audit.sentence.platform_left = {actor} left the platform {target}
     *   audit.sentence.platform_plan_changed = {actor} changed platform plan {target}
     *   audit.sentence.platform_plan_created = {actor} added platform plan {target}
     *   audit.sentence.platform_rule_changed = {actor} changed a platform rule: {target}
     *   audit.sentence.platform_vendor_approved = {actor} approved vendor {target}
     *   audit.sentence.platform_vendor_changed = {actor} changed the plan, categories or commission of vendor {target}
     *   audit.sentence.platform_vendor_invited = {actor} invited {target} to sell on the platform
     *   audit.sentence.platform_vendor_refused = {actor} refused vendor {target}
     *   audit.sentence.platform_vendor_removed = {actor} removed vendor {target} from the platform
     *   audit.sentence.platform_vendor_resumed = {actor} ended the suspension of vendor {target}
     *   audit.sentence.platform_vendor_suspended = {actor} suspended vendor {target}
     *   audit.sentence.plugin_enable = {actor} turned on a plugin
     *   audit.sentence.plugin_enable_migrate_failed = A plugin could not be turned on
     *   audit.sentence.plugin_secret_deleted = {actor} removed a plugin secret
     *   audit.sentence.plugin_secret_set = {actor} set a plugin secret
     *   audit.sentence.plugin_store_unsigned_installed = {actor} installed a store plugin that Whity hasn't signed
     *   audit.sentence.plugin_store_unsigned_refused = A store plugin that Whity hasn't signed was refused
     *   audit.sentence.plugin_store_unsigned_turned_off = {actor} stopped unsigned store plugins from being installed
     *   audit.sentence.plugin_store_unsigned_turned_on = {actor} allowed store plugins that Whity hasn't signed
     *   audit.sentence.plugin_upload = {actor} uploaded a plugin
     *   audit.sentence.printing_code_made = {actor} made a code to connect a computer that prints
     *   audit.sentence.printing_computer_approved = {actor} let computer {target} print for Whity
     *   audit.sentence.printing_computer_paired = Computer {target} asked to print for Whity
     *   audit.sentence.printing_computer_removed = {actor} removed printing computer {target}
     *   audit.sentence.printing_job_cancelled = A print by {actor} on {target} was cancelled
     *   audit.sentence.printing_job_expired = A print by {actor} on {target} ran out of time
     *   audit.sentence.printing_job_failed = A print by {actor} on {target} failed
     *   audit.sentence.printing_job_sent = {actor} printed on {target}
     *   audit.sentence.printing_job_unknown = A print by {actor} on {target} may have come out
     *   audit.sentence.printing_printer_changed = {actor} changed printer {target}
     *   audit.sentence.printing_printer_turned_off = {actor} turned off printer {target}
     *   audit.sentence.printing_printer_turned_on = {actor} turned on printer {target}
     *   audit.sentence.printing_turned_off = {actor} turned off printing from Whity
     *   audit.sentence.printing_turned_on = {actor} turned on printing from Whity
     *   audit.sentence.private_chat_deletion_planned = Old private chats were counted; they are deleted in a week
     *   audit.sentence.private_chat_group_changed = {actor} changed a group with private people
     *   audit.sentence.private_chat_group_created = {actor} made a group from a list
     *   audit.sentence.private_chat_closed = {actor} closed a chat with a private person
     *   audit.sentence.private_chat_invited = {actor} invited a person on a list
     *   audit.sentence.private_chat_invites_asked = {actor} asked to invite people on a list
     *   audit.sentence.private_chat_invites_stopped = {actor} stopped the invitations that waited
     *   audit.sentence.private_chat_kept_time_over = Old private chats were deleted
     *   audit.sentence.private_chat_message_removed = {actor} removed a message from a group with private people
     *   audit.sentence.private_chat_opened_again = {actor} opened a closed chat with a private person again
     *   audit.sentence.private_chat_person_may_write = {actor} let a person write in a group again
     *   audit.sentence.private_chat_person_stopped = {actor} stopped a person writing in a group
     *   audit.sentence.private_chat_report_decided = {actor} decided a report about a private chat
     *   audit.sentence.private_chat_reported = A message in a private chat was reported
     *   audit.sentence.private_chat_settings_changed = {actor} changed the workspace's private chats
     *   audit.sentence.profile_email_added = {actor} added an email address
     *   audit.sentence.profile_email_primary_set = {actor} changed their main email address
     *   audit.sentence.profile_email_removed = {actor} removed an email address
     *   audit.sentence.profile_email_verification_resent = {actor} asked for another confirmation email
     *   audit.sentence.role_created = {actor} created role {target}
     *   audit.sentence.role_deleted = {actor} deleted role {target}
     *   audit.sentence.role_permission_given = {actor} let role {target} read visit records
     *   audit.sentence.role_visit_records_person_added = {actor} put somebody in role {target}, which reads visit records
     *   audit.sentence.role_updated = {actor} changed role {target}
     *   audit.sentence.route_approved = {actor} approved {target}
     *   audit.sentence.route_declined = {actor} declined to sign {target}
     *   audit.sentence.route_rejected = {actor} did not approve {target}
     *   audit.sentence.route_sent_back = {actor} sent back {target}
     *   audit.sentence.route_signed = {actor} signed {target}
     *   audit.sentence.security_2fa_policy_created = {actor} added a two-step rule
     *   audit.sentence.security_2fa_policy_deleted = {actor} removed a two-step rule
     *   audit.sentence.security_2fa_policy_reminded = {actor} reminded {target} to set up two-step sign-in
     *   audit.sentence.security_2fa_policy_updated = {actor} changed a two-step rule
     *   audit.sentence.settings_changed = {actor} changed settings
     *   audit.sentence.settings_mail_oauth_credentials_changed = {actor} changed the OAuth sign-in for outgoing email
     *   audit.sentence.look_comparison_chosen = {actor} made one of the compared looks the normal one
     *   audit.sentence.look_comparison_started = {actor} started comparing looks
     *   audit.sentence.look_comparison_stopped = {actor} stopped comparing looks
     *   audit.sentence.splash_changed = {actor} changed the splash screen {target}
     *   audit.sentence.splash_created = {actor} made the splash screen {target}
     *   audit.sentence.splash_deleted = {actor} deleted the splash screen {target}
     *   audit.sentence.splash_ended = {actor} ended the splash screen {target}
     *   audit.sentence.splash_kinds_changed = {actor} chose which of the operator’s splash screens to show
     *   audit.sentence.splash_published = {actor} published the splash screen {target}
     *   audit.sentence.taxonomy_tag_deleted = {actor} deleted a tag
     *   audit.sentence.taxonomy_tag_group_deleted = {actor} deleted a tag group
     *   audit.sentence.tenant_created = {actor} created workspace {target}
     *   audit.sentence.tenant_deleted = {actor} deleted workspace {target}
     *   audit.sentence.tenant_invitation_accept_failed = An invitation could not be accepted
     *   audit.sentence.tenant_invitation_accepted = {actor} accepted an invitation
     *   audit.sentence.tenant_invitation_created = {actor} invited someone
     *   audit.sentence.tenant_invitation_declined = {actor} declined an invitation
     *   audit.sentence.tenant_invitation_resent = {actor} sent an invitation again
     *   audit.sentence.tenant_invitation_revoked = {actor} cancelled an invitation
     *   audit.sentence.tenant_signup_approved = {actor} let someone join as a customer
     *   audit.sentence.tenant_signup_confirmed = {actor} confirmed their email to join as a customer
     *   audit.sentence.tenant_signup_rejected = {actor} turned down a customer sign-up
     *   audit.sentence.tenant_signup_requested = Someone asked to join as a customer
     *   audit.sentence.tenant_signup_settings_updated = {actor} changed the sign-up settings
     *   audit.sentence.tenant_updated = {actor} changed workspace {target}
     *   audit.sentence.user_created = {actor} added {target}
     *   audit.sentence.user_access_given_back = {actor} gave {target} access to the workspace again
     *   audit.sentence.user_suspended = {actor} suspended {target}
     *   audit.sentence.user_deleted = {actor} removed {target}
     *   audit.sentence.user_group_deleted = {actor} deleted a group
     *   audit.sentence.user_made_staff = {actor} made {target} staff
     *   audit.sentence.connection_accepted = {actor} accepted the first sync of connection {target}
     *   audit.sentence.connection_changed = {actor} changed connection {target}
     *   audit.sentence.connection_created = {actor} connected {target}
     *   audit.sentence.connection_deleted = {actor} deleted connection {target}
     *   audit.sentence.connection_disconnected = {actor} disconnected {target}
     *   audit.sentence.connection_paused = {actor} paused connection {target}
     *   audit.sentence.connection_record_left = {actor} left a record unsent through connection {target}
     *   audit.sentence.connection_record_linked = {actor} linked a record through connection {target}
     *   audit.sentence.connection_record_sent_again = {actor} sent a record again through connection {target}
     *   audit.sentence.job_left = {actor} left the stopped job {target}
     *   audit.sentence.job_run_again = {actor} ran the stopped job {target} again
     *   audit.sentence.connection_resumed = {actor} resumed connection {target}
     *   audit.sentence.connection_signed_in = {actor} signed in to connection {target} again
     *   audit.sentence.user_membership_added = {actor} added {target} to the workspace
     *   audit.sentence.user_membership_removed = {actor} removed {target} from the workspace
     *   audit.sentence.user_updated = {actor} changed {target}
     *   audit.sentence.payment_captured = {actor} took the money of a payment
     *   audit.sentence.payment_dealt_with = {actor} dealt with a payment's problem
     *   audit.sentence.payment_refunded = {actor} gave a customer money back
     *   audit.sentence.payment_settings_changed = {actor} changed how the workspace takes payments
     *   audit.sentence.payment_voided = {actor} let a payment go
     *   audit.sentence.subscription_ended_elsewhere = {actor} noted that the subscription of {target} was ended at the payment provider
     *   audit.sentence.webhook_changed = {actor} changed webhook {target}
     *   audit.sentence.webhook_created = {actor} made webhook {target}
     *   audit.sentence.webhook_deleted = {actor} deleted webhook {target}
     *   audit.sentence.webhook_paused = {actor} paused webhook {target}
     *   audit.sentence.webhook_resumed = {actor} resumed webhook {target}
     *   audit.sentence.webhook_secret_replaced = {actor} replaced the secret of webhook {target}
     *   audit.sentence.workspace_deletion_requested = {actor} asked to delete {target}
     *   audit.sentence.workspace_deletion_cancelled = {actor} kept {target}
     *   audit.sentence.workspace_deletion_brought_forward = {actor} ended the 14 days of {target}
     *   audit.sentence.workspace_deleted = Everything in {target} is gone
     *   audit.sentence.workspace_export_downloaded = {actor} downloaded a copy of everything in the workspace
     *   audit.sentence.workspace_export_requested = {actor} asked for a copy of everything in the workspace
     *   audit.sentence.workspace_kept_not_noted = {target} was kept, but this could not be noted outside the database. Do not restore an older backup without checking it
     *   audit.sentence.workspace_left = {actor} left the workspace
     *   audit.sentence.workspace_purge_started = Deleting {target} began
     *   audit.sentence.workspace_purge_waiting = Deleting {target} is waiting
     *   audit.target.api_key = an API key
     *   audit.target.connection = a connection
     *   audit.target.job = a background job
     *   audit.target.agent = an agent
     *   audit.target.person = a person
     *   audit.target.platform = the platform
     *   audit.target.platform_category = a category
     *   audit.target.platform_plan = a plan
     *   audit.target.platform_vendor = a vendor
     *   audit.target.record = a record
     *   audit.target.role = a role
     *   audit.target.unit = a unit
     *   audit.target.customer = a customer
     *   audit.target.payment = a payment
     *   audit.target.computer = a computer
     *   audit.target.printer = a printer
     *   audit.target.webhook = a webhook
     *   audit.target.workspace = a workspace
     *
     * @var array<string, string>
     */
    private const TEMPLATES = [
        'agent.action.ran' => '{actor} did: {target}',
        'agent.action.undone' => '{actor} undid an action by {target}',
        'agent.assignment.created' => '{actor} assigned agent {target}',
        'agent.assignment.grant_changed' => '{actor} changed what agent {target} may do',
        'agent.assignment.revoked' => '{actor} removed an assignment of agent {target}',
        'agent.created' => '{actor} created agent {target}',
        'agent.credential.issued' => '{actor} issued a credential for agent {target}',
        'agent.proposal.approved' => '{actor} approved a suggestion',
        'agent.proposal.declined' => '{actor} declined a suggestion',
        'agent.updated' => '{actor} changed agent {target}',
        'ai.key.removed' => '{actor} removed an AI provider key',
        'ai.key.rotated' => '{actor} replaced an AI provider key',
        'ai.key.set' => '{actor} added an AI provider key',
        'ai.key.sharing_changed' => '{actor} changed whether workspaces use the operator\'s AI keys',
        'api_key.changed' => '{actor} changed API key {target}',
        'api_key.created' => '{actor} made API key {target}',
        'api_key.revoked' => '{actor} revoked API key {target}',
        'api_key.used' => '{actor} used API key {target}',
        'audit.exported' => '{actor} exported the audit log',
        'auth.2fa.disabled' => '{actor} turned off two-step sign-in',
        'calendar.attendance.marked' => '{actor} marked whether a customer came',
        'calendar.attendance.reset' => '{actor} started a customer\'s count again',
        // WHIT-2075: a person's calendar kept in step with an outside one. Never what an event says.
        'calendar.sync.on' => '{target} connected their calendar to an outside one',
        'calendar.sync.off' => 'The calendar sync of {target} ended',
        'calendar.sync.event_added' => 'The calendar sync of {target} added an outside event',
        'calendar.sync.event_changed' => 'The calendar sync of {target} changed an outside event',
        'calendar.sync.event_removed' => 'The calendar sync of {target} removed an outside event',
        'calendar.sync.own_changed' => 'The calendar sync of {target} changed their own event',
        'calendar.sync.own_cancelled' => 'The calendar sync of {target} cancelled their own event',
        // WHIT-1565 (SH.4): the shared calendars.
        'calendar.shared_category.changed' => '{actor} changed shared calendar category {target}',
        'calendar.shared_category.created' => '{actor} added shared calendar category {target}',
        'calendar.shared_event.changed' => '{actor} changed {target} in a shared calendar',
        'calendar.shared_event.created' => '{actor} added {target} to a shared calendar',
        'calendar.shared_event.deleted' => '{actor} removed {target} from a shared calendar',
        'chat.events.changed' => '{actor} changed what Whity posts in a channel',
        'chat.webhook.created' => '{actor} let a program post to a channel',
        'chat.webhook.deleted' => '{actor} stopped a program posting to a channel',
        // WHIT-1742: chats with private people. Never the words.
        'printing.code_made' => '{actor} made a code to connect a computer that prints',
        'printing.computer_approved' => '{actor} let computer {target} print for Whity',
        'printing.computer_paired' => 'Computer {target} asked to print for Whity',
        'printing.computer_removed' => '{actor} removed printing computer {target}',
        'printing.job_cancelled' => 'A print by {actor} on {target} was cancelled',
        'printing.job_expired' => 'A print by {actor} on {target} ran out of time',
        'printing.job_failed' => 'A print by {actor} on {target} failed',
        'printing.job_sent' => '{actor} printed on {target}',
        'printing.job_unknown' => 'A print by {actor} on {target} may have come out',
        'printing.printer_changed' => '{actor} changed printer {target}',
        'printing.printer_turned_off' => '{actor} turned off printer {target}',
        'printing.printer_turned_on' => '{actor} turned on printer {target}',
        'printing.turned_off' => '{actor} turned off printing from Whity',
        'printing.turned_on' => '{actor} turned on printing from Whity',
        'private_chat.group_changed' => '{actor} changed a group with private people',
        'private_chat.group_created' => '{actor} made a group from a list',
        'private_chat.closed' => '{actor} closed a chat with a private person',
        'private_chat.invited' => '{actor} invited a person on a list',
        'private_chat.invites_asked' => '{actor} asked to invite people on a list',
        'private_chat.invites_stopped' => '{actor} stopped the invitations that waited',
        // WHIT-1747: numbers only, in the details.
        'private_chat.deletion_planned' => 'Old private chats were counted; they are deleted in a week',
        'private_chat.kept_time_over' => 'Old private chats were deleted',
        'private_chat.message_removed' => '{actor} removed a message from a group with private people',
        'private_chat.opened_again' => '{actor} opened a closed chat with a private person again',
        'private_chat.person_may_write' => '{actor} let a person write in a group again',
        'private_chat.person_stopped' => '{actor} stopped a person writing in a group',
        'private_chat.report_decided' => '{actor} decided a report about a private chat',
        'private_chat.reported' => 'A message in a private chat was reported',
        'private_chat.settings_changed' => '{actor} changed the workspace\'s private chats',
        // WHIT-1443 (AP.21): every read and change of a visit record.
        'calendar.visit.viewed' => '{actor} opened a visit record',
        'calendar.visit.written' => '{actor} wrote a visit\'s notes',
        'calendar.visit.finished' => '{actor} finished a visit',
        'calendar.visit.corrected' => '{actor} added a correction to a visit',
        'calendar.visit.file_added' => '{actor} added a file to a visit',
        'calendar.visit.file_read' => '{actor} opened a file on a visit',
        // WHIT-1445 (AP.26): money moves only on a person's click.
        'calendar.deposit.refunded' => '{actor} refunded the deposit on a booking',
        'auth.2fa.enabled' => '{actor} turned on two-step sign-in',
        'auth.2fa.verify_failure' => '{actor} entered a wrong two-step code',
        'auth.2fa.verify_success' => '{actor} confirmed a two-step code',
        'auth.2fa_recovery.approved' => '{actor} approved a two-step recovery',
        'auth.2fa_recovery.confirm_failed' => 'A two-step recovery link failed',
        'auth.2fa_recovery.forced' => '{actor} reset two-step sign-in for {target}',
        'auth.2fa_recovery.rejected' => '{actor} rejected a two-step recovery',
        'auth.2fa_recovery.requested' => '{actor} asked to recover two-step sign-in',
        'auth.2fa_recovery.reset_link_sent' => 'A two-step recovery link was sent',
        'auth.2fa_recovery.submitted' => '{actor} sent a two-step recovery for approval',
        'auth.2fa_recovery.two_factor_cleared' => 'Two-step sign-in was cleared for {target}',
        // WHIT-357: devices and connected sign-in accounts.
        'auth.device.enrolled' => '{actor} added a device',
        'auth.device.revoked' => '{actor} removed a device',
        'auth.email.change_requested' => '{actor} asked to change their sign-in email',
        'auth.identity.linked' => '{actor} connected a sign-in account',
        'auth.identity.unlinked' => '{actor} removed a connected sign-in account',
        'auth.identity_provider.created' => '{actor} added a sign-in provider',
        'auth.identity_provider.deleted' => '{actor} removed a sign-in provider',
        'auth.identity_provider.updated' => '{actor} changed a sign-in provider',
        'auth.login.2fa_required' => '{actor} was asked for a two-step code',
        'auth.login.failure' => '{actor} failed to sign in',
        'auth.login.success' => '{actor} signed in',
        'auth.logout' => '{actor} signed out',
        'auth.password.changed' => '{actor} changed their password',
        'auth.password_reset.admin_requested' => '{actor} asked for a password reset for {target}',
        'auth.password_reset.approved' => '{actor} approved a password reset',
        'auth.password_reset.awaiting_approval_notified' => 'Approvers were told about a password reset',
        'auth.password_reset.completed' => '{actor} reset a password',
        'auth.password_reset.failed' => 'A password reset failed',
        'auth.password_reset.rejected' => '{actor} rejected a password reset',
        'auth.password_reset.requested' => '{actor} asked to reset a password',
        'auth.password_reset.submitted_for_approval' => 'A password reset is waiting for approval',
        'auth.refresh.failure' => '{actor} could not stay signed in',
        'auth.refresh_token_reuse_detected' => 'A used sign-in token was tried again for {actor}, so the session was ended',
        'auth.refresh_answer_lost' => "{actor}'s phone missed a sign-in renewal and was given a new one",
        'auth.session.revoked' => '{actor} ended a session',
        'auth.session.revoked_others' => '{actor} ended their other sessions',
        'auth.two_factor_policy.enrollment_required' => '{actor} must set up two-step sign-in',
        'auth.two_factor_policy.login_refused' => '{actor} was refused sign-in because two-step sign-in is not set up',
        'billing.plan_changed' => '{actor} changed the plan',
        'documents.comment.reopened' => '{actor} reopened a comment',
        'documents.comment.resolved' => '{actor} resolved a comment',
        'documents.document.file_added' => '{actor} added a finished PDF to a document',
        'documents.document.read_by_plugin' => '{actor} read a finished document',
        'documents.document.withdrawn' => '{actor} withdrew a document',
        'documents.plugin_reading.off' => 'A plugin can no longer read documents for {target}',
        'documents.plugin_reading.on' => '{target} let a plugin read the documents they may see',
        'documents.suggestion.created' => '{actor} suggested a change',
        'email.verification.confirmed' => '{actor} confirmed an email address',
        'email.verification.failed' => 'An email confirmation failed',
        'email.verification.requested' => '{actor} asked to confirm an email address',
        'loyalty.balance.corrected' => '{actor} corrected the loyalty balance of {target}',
        'loyalty.code.renewed' => '{actor} got a new code for their loyalty card',
        'loyalty.entry.undone' => '{actor} undid a loyalty entry of {target}',
        'loyalty.name_check.done' => "{actor} checked a customer's name before a reward",
        'loyalty.name_check.off' => "{actor} turned off asking for a customer's name before a reward",
        'loyalty.name_check.on' => "{actor} turned on asking for a customer's name before a reward",
        'loyalty.program.changed' => '{actor} changed loyalty programme {target}',
        'loyalty.program.created' => '{actor} made loyalty programme {target}',
        'loyalty.reward.changed' => '{actor} changed loyalty reward {target}',
        'loyalty.reward.created' => '{actor} added loyalty reward {target}',
        'loyalty.referral.approved' => '{actor} gave the referral perks of {target}',
        'loyalty.referral.attached' => '{actor} added who invited {target}',
        'loyalty.referral.declined' => '{actor} refused the referral perks of {target}',
        'loyalty.referrals.changed' => '{actor} changed how referrals work',
        'mcp.app.allowed' => '{actor} let AI app {target} in again',
        'mcp.app.refused' => '{actor}: AI app {target} tried again after its access was removed',
        'mcp.app.revoked' => '{actor} removed the access of AI app {target}',
        'mcp.connection.created' => '{actor} connected an AI app',
        'mcp.connection.revoked' => '{actor} disconnected an AI app',
        'mcp.resources.read' => '{actor} read data through a connected AI app',
        'mcp.token.grant_changed' => '{actor} changed what a connected AI app may do',
        'mcp.tools.call' => '{actor} used a tool through a connected AI app',
        'notification.delivery.failed' => '{actor}: a notification could not be sent',
        'notification.delivery.queued' => '{actor} queued a notification',
        'notification.delivery.sent' => '{actor} sent a notification',
        'ou.created' => '{actor} created unit {target}',
        'ou.deleted' => '{actor} deleted unit {target}',
        'ou.role_assigned' => '{actor} gave unit {target} a role',
        'ou.role_removed' => '{actor} took a role from unit {target}',
        'ou.updated' => '{actor} changed unit {target}',
        'plan.subscriber.moved' => '{actor} moved a workspace to another plan',
        'platform.applied' => '{actor} applied to sell on {target}',
        'platform.category_changed' => '{actor} changed platform category {target}',
        'platform.category_created' => '{actor} added platform category {target}',
        'platform.category_deleted' => '{actor} deleted platform category {target}',
        'platform.changed' => '{actor} changed platform {target}',
        'platform.created' => '{actor} started platform {target}',
        'platform.declined' => '{actor} declined the invitation of {target}',
        'platform.invitation_withdrawn' => '{actor} took back the invitation of {target}',
        'platform.joined' => '{actor} joined the platform {target}',
        'platform.left' => '{actor} left the platform {target}',
        'platform.plan_changed' => '{actor} changed platform plan {target}',
        'platform.plan_created' => '{actor} added platform plan {target}',
        'platform.rule_changed' => '{actor} changed a platform rule: {target}',
        'platform.vendor_approved' => '{actor} approved vendor {target}',
        'platform.vendor_changed' => '{actor} changed the plan, categories or commission of vendor {target}',
        'platform.vendor_invited' => '{actor} invited {target} to sell on the platform',
        'platform.vendor_refused' => '{actor} refused vendor {target}',
        'platform.vendor_removed' => '{actor} removed vendor {target} from the platform',
        'platform.vendor_resumed' => '{actor} ended the suspension of vendor {target}',
        'platform.vendor_suspended' => '{actor} suspended vendor {target}',
        'plugin.enable' => '{actor} turned on a plugin',
        'plugin.enable.migrate_failed' => 'A plugin could not be turned on',
        'plugin.secret.deleted' => '{actor} removed a plugin secret',
        'plugin.secret.set' => '{actor} set a plugin secret',
        'plugin.store_unsigned.installed' => "{actor} installed a store plugin that Whity hasn't signed",
        'plugin.store_unsigned.refused' => "A store plugin that Whity hasn't signed was refused",
        'plugin.store_unsigned.turned_off' => '{actor} stopped unsigned store plugins from being installed',
        'plugin.store_unsigned.turned_on' => "{actor} allowed store plugins that Whity hasn't signed",
        'plugin.upload' => '{actor} uploaded a plugin',
        'profile_email.added' => '{actor} added an email address',
        'profile_email.primary_set' => '{actor} changed their main email address',
        'profile_email.removed' => '{actor} removed an email address',
        'profile_email.verification_resent' => '{actor} asked for another confirmation email',
        'role.created' => '{actor} created role {target}',
        'role.deleted' => '{actor} deleted role {target}',
        'role.permission_given' => '{actor} let role {target} read visit records',
        'role.visit_records_person_added' => '{actor} put somebody in role {target}, which reads visit records',
        'role.updated' => '{actor} changed role {target}',
        'route.approved' => '{actor} approved {target}',
        'route.declined' => '{actor} declined to sign {target}',
        'route.rejected' => '{actor} did not approve {target}',
        'route.sent_back' => '{actor} sent back {target}',
        'route.signed' => '{actor} signed {target}',
        'security.2fa_policy.created' => '{actor} added a two-step rule',
        'security.2fa_policy.deleted' => '{actor} removed a two-step rule',
        'security.2fa_policy.reminded' => '{actor} reminded {target} to set up two-step sign-in',
        'security.2fa_policy.updated' => '{actor} changed a two-step rule',
        'settings.changed' => '{actor} changed settings',
        'settings.mail_oauth_credentials_changed' => '{actor} changed the OAuth sign-in for outgoing email',
        // WHIT-1819: comparing two looks. Never who has which.
        'look_comparison.chosen' => '{actor} made one of the compared looks the normal one',
        'look_comparison.started' => '{actor} started comparing looks',
        'look_comparison.stopped' => '{actor} stopped comparing looks',
        // WHIT-1802: splash screens after sign-in. Never who saw one.
        'splash.changed' => '{actor} changed the splash screen {target}',
        'splash.created' => '{actor} made the splash screen {target}',
        'splash.deleted' => '{actor} deleted the splash screen {target}',
        'splash.ended' => '{actor} ended the splash screen {target}',
        'splash.kinds.changed' => '{actor} chose which of the operator’s splash screens to show',
        'splash.published' => '{actor} published the splash screen {target}',
        'taxonomy.tag.deleted' => '{actor} deleted a tag',
        'taxonomy.tag_group.deleted' => '{actor} deleted a tag group',
        'tenant.created' => '{actor} created workspace {target}',
        'tenant.deleted' => '{actor} deleted workspace {target}',
        'tenant.handle_changed' => '{actor} changed the workspace handle',
        'tenant.invitation.accept_failed' => 'An invitation could not be accepted',
        'tenant.invitation.accepted' => '{actor} accepted an invitation',
        'tenant.invitation.created' => '{actor} invited someone',
        'tenant.invitation.declined' => '{actor} declined an invitation',
        'tenant.invitation.resent' => '{actor} sent an invitation again',
        'tenant.invitation.revoked' => '{actor} cancelled an invitation',
        'tenant.signup.approved' => '{actor} let someone join as a customer',
        'tenant.signup.confirmed' => '{actor} confirmed their email to join as a customer',
        'tenant.signup.rejected' => '{actor} turned down a customer sign-up',
        'tenant.signup.requested' => 'Someone asked to join as a customer',
        'tenant.signup.settings_updated' => '{actor} changed the sign-up settings',
        'tenant.updated' => '{actor} changed workspace {target}',
        'user.access_given_back' => '{actor} gave {target} access to the workspace again',
        'user.created' => '{actor} added {target}',
        'user.deleted' => '{actor} removed {target}',
        'user.suspended' => '{actor} suspended {target}',
        'user.made_staff' => '{actor} made {target} staff',
        'user.membership.added' => '{actor} added {target} to the workspace',
        'connection.accepted' => '{actor} accepted the first sync of connection {target}',
        'connection.changed' => '{actor} changed connection {target}',
        'connection.created' => '{actor} connected {target}',
        'connection.deleted' => '{actor} deleted connection {target}',
        'connection.disconnected' => '{actor} disconnected {target}',
        'connection.paused' => '{actor} paused connection {target}',
        'connection.record_left' => '{actor} left a record unsent through connection {target}',
        'connection.record_linked' => '{actor} linked a record through connection {target}',
        'connection.record_sent_again' => '{actor} sent a record again through connection {target}',
        'job.left' => '{actor} left the stopped job {target}',
        'job.run_again' => '{actor} ran the stopped job {target} again',
        'connection.resumed' => '{actor} resumed connection {target}',
        'connection.signed_in' => '{actor} signed in to connection {target} again',
        'user.membership.removed' => '{actor} removed {target} from the workspace',
        'user.updated' => '{actor} changed {target}',
        'user_group.deleted' => '{actor} deleted a group',
        'payment.captured' => '{actor} took the money of a payment',
        'payment.dealt_with' => '{actor} dealt with a payment\'s problem',
        'payment.refunded' => '{actor} gave a customer money back',
        'payment.settings_changed' => '{actor} changed how the workspace takes payments',
        'payment.voided' => '{actor} let a payment go',
        'subscription.ended_elsewhere' => '{actor} noted that the subscription of {target} was ended at the payment provider',
        'webhook.changed' => '{actor} changed webhook {target}',
        'webhook.created' => '{actor} made webhook {target}',
        'webhook.deleted' => '{actor} deleted webhook {target}',
        'webhook.paused' => '{actor} paused webhook {target}',
        'webhook.resumed' => '{actor} resumed webhook {target}',
        'webhook.secret_replaced' => '{actor} replaced the secret of webhook {target}',
        'workspace.deletion_requested' => '{actor} asked to delete {target}',
        'workspace.deletion_cancelled' => '{actor} kept {target}',
        'workspace.deletion_brought_forward' => '{actor} ended the 14 days of {target}',
        'workspace.deleted' => 'Everything in {target} is gone',
        'workspace.export_downloaded' => '{actor} downloaded a copy of everything in the workspace',
        'workspace.export_requested' => '{actor} asked for a copy of everything in the workspace',
        'workspace.kept_not_noted' => '{target} was kept, but this could not be noted outside the database. Do not restore an older backup without checking it',
        'workspace.left' => '{actor} left the workspace',
        'workspace.purge_started' => 'Deleting {target} began',
        'workspace.purge_waiting' => 'Deleting {target} is waiting',
    ];

    /**
     * Action prefixes per area. First match wins, so `tenant.invitation.` sits
     * before `tenant.`; anything else is `other`.
     *
     * @var array<string, list<string>>
     */
    private const AREA_PREFIXES = [
        'security' => ['auth.', 'security.', 'email.verification.', 'profile_email.', 'api_key.', 'webhook.', 'connection.'],
        'people' => ['tenant.invitation.', 'user.', 'user_group.', 'role.', 'ou.', 'delegation.', 'relation.'],
        'documents' => ['documents.', 'document.', 'data_type.', 'forms.', 'form.', 'route.'],
        'agents' => ['agent.', 'mcp.', 'ai.'],
        'plugins' => ['plugin.'],
        'billing' => ['billing.', 'plan.', 'subscription.'],
        'workspace' => ['printing.', 'tenant.', 'taxonomy.', 'settings.', 'audit.', 'notification.', 'platform.'],
    ];

    public static function template(string $action): ?string
    {
        return self::TEMPLATES[$action] ?? null;
    }

    public static function key(string $action): string
    {
        return 'audit.sentence.' . str_replace('.', '_', $action);
    }

    public static function areaOf(string $action): string
    {
        foreach (self::AREA_PREFIXES as $area => $prefixes) {
            foreach ($prefixes as $prefix) {
                if (str_starts_with($action, $prefix)) {
                    return $area;
                }
            }
        }

        return 'other';
    }

    /**
     * The action prefixes of one area, or null for `other` or an unknown area.
     *
     * @return list<string>|null
     */
    public static function prefixes(string $area): ?array
    {
        return self::AREA_PREFIXES[$area] ?? null;
    }

    /**
     * The prefixes of the areas listed before this one. Filtering by an area has
     * to skip them, or `workspace`'s `tenant.` would also match the invitations
     * that `people` claims first.
     *
     * @return list<string>
     */
    public static function earlierPrefixes(string $area): array
    {
        $earlier = [];
        foreach (self::AREA_PREFIXES as $name => $prefixes) {
            if ($name === $area) {
                break;
            }
            array_push($earlier, ...$prefixes);
        }

        return $earlier;
    }

    /**
     * Every prefix of the named areas, which `other` is the opposite of.
     *
     * @return list<string>
     */
    public static function allPrefixes(): array
    {
        return array_merge(...array_values(self::AREA_PREFIXES));
    }

    /** "plugin.acme.thing_done" -> "Plugin acme thing done". */
    public static function humanize(string $action): string
    {
        $words = trim((string) preg_replace('/[._:-]+/', ' ', $action));

        return $words === '' ? $action : ucfirst($words);
    }
}
