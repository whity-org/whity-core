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
     *   audit.csv.details = Details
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
     *   audit.sentence.problem_report_answered = {actor} answered problem report {target}
     *   audit.sentence.problem_report_passed_on = {actor} passed on problem report {target} to the platform administrators
     *   audit.sentence.problem_report_status_changed = {actor} changed the status of problem report {target}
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
     *   audit.sentence.accounting_tax_code_archived = {actor} archived a sales tax rate
     *   audit.sentence.accounting_year_reopened = {actor} opened a closed year again
     *   audit.sentence.agent_archived = {actor} archived agent {target}
     *   audit.sentence.agent_paused = {actor} paused agent {target}
     *   audit.sentence.agent_proposal_came_back = A suggestion {actor} had approved was not done, and waits for an answer again
     *   audit.sentence.agent_proposal_decline_undone = {actor} took back declining a suggestion
     *   audit.sentence.agent_proposal_held = {actor} approved a suggestion, to be done after a short wait
     *   audit.sentence.agent_proposal_taken_back = {actor} took back approving a suggestion
     *   audit.sentence.agent_question_answered = {actor} answered an assistant’s question
     *   audit.sentence.agent_question_asked = {actor} asked a question
     *   audit.sentence.agent_question_taken_back = {actor} took back a question
     *   audit.sentence.agent_restored = {actor} restored agent {target}
     *   audit.sentence.agent_resumed = {actor} resumed agent {target}
     *   audit.sentence.app_message_changed = {actor} changed a message shown in the apps
     *   audit.sentence.app_message_created = {actor} created a message to show in the apps
     *   audit.sentence.app_message_removed = {actor} removed a message shown in the apps
     *   audit.sentence.app_version_removed = {actor} removed the version details of an app
     *   audit.sentence.app_version_set = {actor} set the versions an app may use
     *   audit.sentence.auth_2fa_recovery_check_recorded = {actor} noted how they checked who asked for a two-step recovery
     *   audit.sentence.auth_2fa_recovery_first_approved = {actor} approved a two-step recovery. A second admin has to approve it too
     *   audit.sentence.auth_device_exchange = {actor} signed in on a connected device
     *   audit.sentence.auth_login_address_limited = Sign-ins from one internet address were stopped for a while after too many tries
     *   audit.sentence.auth_login_email_limited = Sign-ins with one email address were stopped for a while after too many tries
     *   audit.sentence.auth_login_profile_limited = Sign-ins to one account were stopped for a while after too many tries
     *   audit.sentence.auth_login_sso = {actor} signed in with an identity provider
     *   audit.sentence.auth_logout_others = {actor} signed out everywhere else
     *   audit.sentence.auth_native_cancelled = {actor} chose not to sign in to an app
     *   audit.sentence.auth_native_code_issued = {actor} agreed to sign in to an app
     *   audit.sentence.auth_native_exchange_refused = A sign-in to an app was refused
     *   audit.sentence.auth_native_exchanged = An app finished signing somebody in
     *   audit.sentence.auth_operator_link_failed = A one-time sign-in link was refused
     *   audit.sentence.auth_operator_link_issued = {actor} made a one-time sign-in link for a platform operator
     *   audit.sentence.auth_operator_link_used = A platform operator signed in with a one-time link
     *   audit.sentence.auth_password_sign_in_forced_off = {actor} turned off password sign-in, though some operators had no other way in
     *   audit.sentence.auth_session_kept = {actor} stayed signed in on this device after the other sessions ended
     *   audit.sentence.auth_tenant_switch = {actor} switched to another workspace
     *   audit.sentence.auth_tenant_switch_failure = {actor} could not switch to another workspace
     *   audit.sentence.auth_whity_id_checked = {actor} checked the connection to Whity ID
     *   audit.sentence.auth_whity_id_connected = {actor} connected Whity ID
     *   audit.sentence.auth_whity_id_disconnected = {actor} disconnected Whity ID
     *   audit.sentence.away_ended = {actor} came back from being away
     *   audit.sentence.away_started = {actor} set the days they are away and who decides for them
     *   audit.sentence.billing_access_refreshed = What the plan of {target} allows was checked again
     *   audit.sentence.billing_cash_payment_recorded = {actor} recorded a cash payment
     *   audit.sentence.billing_cash_payment_voided = {actor} cancelled a cash payment
     *   audit.sentence.billing_refunded = {actor} asked for a payment to be refunded
     *   audit.sentence.calendar_desk_staff_late = {actor} moved bookings because a member of staff is running late
     *   audit.sentence.calendar_desk_status = {actor} changed where a visit stands
     *   audit.sentence.code_plugin_access_changed = {actor} changed which workspaces may use {target}
     *   audit.sentence.code_plugin_disabled = {actor} turned off {target} in the workspace
     *   audit.sentence.code_plugin_enabled = {actor} turned on {target} in the workspace
     *   audit.sentence.code_plugin_trial_started = {actor} started a trial of {target}
     *   audit.sentence.contact_address_confirmed = {actor} confirmed that an email address belongs to a contact
     *   audit.sentence.contact_linked = {actor} linked a contact to a person’s account
     *   audit.sentence.contact_unlinked = {actor} unlinked a contact from a person’s account
     *   audit.sentence.customer_area_contact_linked = {actor} was matched to their contact by a confirmed email address
     *   audit.sentence.customer_area_left = {actor} left the customer area
     *   audit.sentence.data_type_delete = {actor} deleted a record for good
     *   audit.sentence.data_type_restore = {actor} restored a record
     *   audit.sentence.data_type_retire = {actor} archived a record
     *   audit.sentence.data_type_trash = {actor} moved a record to the trash
     *   audit.sentence.document_route_handed_over = {actor} handed a step of an approval to somebody else
     *   audit.sentence.documents_agent_request_created = {actor} asked an agent to work on a document
     *   audit.sentence.documents_agent_request_done = {actor} finished the work asked for on a document
     *   audit.sentence.documents_agent_request_failed = {actor} could not do the work asked for on a document
     *   audit.sentence.documents_agent_request_stopped = {actor} stopped the work of an agent on a document
     *   audit.sentence.documents_saved_block_archived = {actor} archived a saved block
     *   audit.sentence.documents_saved_block_created = {actor} saved a block to use again
     *   audit.sentence.documents_saved_block_updated = {actor} changed a saved block
     *   audit.sentence.documents_suggestion_accepted = {actor} accepted a suggested change
     *   audit.sentence.documents_suggestion_rejected = {actor} rejected a suggested change
     *   audit.sentence.feed_disabled = {actor} turned off data feeds
     *   audit.sentence.feed_enabled = {actor} turned on data feeds
     *   audit.sentence.feed_key_created = {actor} created a data feed key
     *   audit.sentence.feed_key_revoked = {actor} revoked a data feed key
     *   audit.sentence.feed_key_used = A data feed key of {actor} was used
     *   audit.sentence.form_submission_route_moved = {actor} moved a form answer to another approval
     *   audit.sentence.forms_certificate_dates_set = {actor} set the dates on an issued document when it was approved
     *   audit.sentence.forms_certificate_paper = {actor} noted whether a certificate is printed and signed
     *   audit.sentence.forms_certificate_ready = {actor} told an applicant that their certificate is ready
     *   audit.sentence.forms_responses_exported = {actor} exported the answers to a form
     *   audit.sentence.forms_submission_withdrawn = {actor} withdrew a form answer
     *   audit.sentence.goal_checked_in = {actor} wrote how a goal is going
     *   audit.sentence.goal_closed = {actor} closed a goal
     *   audit.sentence.goal_created = {actor} created a goal
     *   audit.sentence.goal_updated = {actor} changed a goal
     *   audit.sentence.identity_account_closed = The Whity ID account of {target} was closed
     *   audit.sentence.identity_account_deleted = The Whity ID account of {target} was deleted
     *   audit.sentence.identity_account_reopened = The Whity ID account of {target} was opened again
     *   audit.sentence.kpi_created = {actor} created a KPI
     *   audit.sentence.kpi_hidden_again = {actor} stopped showing a KPI to everyone
     *   audit.sentence.kpi_shown_to_all = {actor} showed a KPI to everyone
     *   audit.sentence.kpi_targets_changed = {actor} changed the targets of a KPI
     *   audit.sentence.kpi_updated = {actor} changed a KPI
     *   audit.sentence.kpi_calendar_created = {actor} created a calendar of KPI periods
     *   audit.sentence.kpi_calendar_removed = {actor} removed a calendar of KPI periods
     *   audit.sentence.kpi_calendar_synced = A plugin updated a calendar of KPI periods
     *   audit.sentence.kpi_calendar_updated = {actor} changed a calendar of KPI periods
     *   audit.sentence.mcp_app_ask_first_changed = {actor} changed whether a connected AI app asks before it changes anything
     *   audit.sentence.mcp_ask_first_required_changed = {actor} changed whether every AI app has to ask before it changes anything
     *   audit.sentence.mcp_change_approved_in_chat = {actor} approved a change in the chat with AI app {target}
     *   audit.sentence.mcp_token_ask_first_changed = {actor} changed whether an AI app with a personal key asks before it changes anything
     *   audit.sentence.mcp_workspace_chosen = {actor} chose this workspace for a connected AI app
     *   audit.sentence.mcp_workspace_refused = A connected AI app was stopped because it meant another workspace
     *   audit.sentence.membership_contact_email_removed = A contact email was removed because its owner removed it from Whity ID
     *   audit.sentence.plan_addon_granted = {actor} gave the workspace an add-on
     *   audit.sentence.plan_addon_revoked = {actor} took an add-on away from the workspace
     *   audit.sentence.plugin_agent_context_granted = {actor} allowed {target} to guide AI agents
     *   audit.sentence.plugin_agent_context_refused = {target} may not guide AI agents, because Whity has not checked it
     *   audit.sentence.plugin_agent_context_revoked = {actor} no longer allows {target} to guide AI agents
     *   audit.sentence.plugin_core_grant_approve = {actor} allowed {target} to give a role permissions
     *   audit.sentence.plugin_core_grant_revoke = {actor} took back permissions {target} gave a role
     *   audit.sentence.plugin_installed = {actor} installed {target}
     *   audit.sentence.plugin_mark_granted = {target} is marked as checked by Whity
     *   audit.sentence.plugin_mark_refused = The proof that Whity checked {target} was refused
     *   audit.sentence.plugin_mark_revoked = Whity withdrew its mark from a version of {target}
     *   audit.sentence.plugin_purged = What {target} had kept was deleted for good
     *   audit.sentence.plugin_reinstalled = {actor} brought back {target}
     *   audit.sentence.plugin_revocations_applied = The list of withdrawn plugin versions was updated
     *   audit.sentence.plugin_revocations_refused = A list of withdrawn plugin versions was refused
     *   audit.sentence.plugin_role_approve = {actor} approved role {target} for a plugin
     *   audit.sentence.plugin_uninstalled = {actor} uninstalled {target}
     *   audit.sentence.plugin_update_refused = {actor} tried to update {target} to a version Whity has withdrawn
     *   audit.sentence.plugin_update_rejected = {actor} turned down an update of {target}
     *   audit.sentence.plugin_update_waiting = An update of {target} asks for more, and waits for approval
     *   audit.sentence.plugin_updated = {actor} updated {target}
     *   audit.sentence.plugin_upload_rejected = {actor} tried to upload {target}, and it was refused
     *   audit.sentence.plugin_upload_staged = {actor} uploaded {target}. It stays off until somebody turns it on
     *   audit.sentence.plugin_store_checkout = {actor} went to the plugin store to buy a plugin
     *   audit.sentence.plugin_store_connected = {actor} connected the plugin store
     *   audit.sentence.plugin_store_disconnected = {actor} disconnected the plugin store
     *   audit.sentence.public_form_key_changed = {actor} changed a key for forms on other sites
     *   audit.sentence.public_form_key_issued = {actor} created a key for forms on other sites
     *   audit.sentence.public_form_key_revoked = {actor} revoked a key for forms on other sites
     *   audit.sentence.route_opinion_answered = {actor} gave the opinion they were asked for
     *   audit.sentence.route_opinion_cancelled = {actor} no longer needs an opinion they asked for
     *   audit.sentence.route_opinion_note_edited = {actor} changed a note from an opinion before passing it on
     *   audit.sentence.route_opinion_note_kept = {actor} kept a note from an opinion
     *   audit.sentence.route_opinion_note_removed = {actor} left out a note from an opinion
     *   audit.sentence.route_opinion_requested = {actor} asked somebody for an opinion
     *   audit.sentence.settings_public_forms_bot_check_changed = {actor} changed the robot check on public forms
     *   audit.sentence.taskaat_connected = {actor} connected Taskaat
     *   audit.sentence.taskaat_disconnected = {actor} disconnected Taskaat
     *   audit.sentence.tenant_plugin_activated = {actor} put a version of {target} to use
     *   audit.sentence.tenant_plugin_automations_switched = {actor} turned the automations of {target} on or off
     *   audit.sentence.tenant_plugin_disabled = {actor} turned off {target}
     *   audit.sentence.tenant_plugin_enabled = {actor} turned on {target}
     *   audit.sentence.tenant_plugin_installed = {actor} installed {target} from the store
     *   audit.sentence.tenant_plugin_publish_refused = {actor} tried to publish {target}, and it was refused
     *   audit.sentence.tenant_plugin_published = {actor} published a version of {target}
     *   audit.sentence.tenant_record_created = {actor} added a record in a plugin
     *   audit.sentence.tenant_record_deleted = {actor} deleted a record in a plugin
     *   audit.sentence.tenant_record_moved = {actor} moved a record in a plugin to another state
     *   audit.sentence.tenant_record_updated = {actor} changed a record in a plugin
     *   audit.sentence.workspace_owner_added = {target} became an owner of the workspace
     *   audit.sentence.workspace_owner_left = {actor}, an owner, left the workspace
     *   audit.sentence.workspace_owner_needed = The workspace has no owner, because the last one’s account was deleted
     *   audit.sentence.workspace_owner_promoted = {target} became the owner, because the last owner’s account was deleted
     *   audit.sentence.workspace_owner_removed = {target} is no longer an owner of the workspace
     *   audit.sentence.workspace_ownership_offer_cancelled = {actor} took back an offer to own the workspace
     *   audit.sentence.workspace_ownership_offer_declined = {actor} declined to own the workspace
     *   audit.sentence.workspace_ownership_offered = {actor} offered {target} to own the workspace
     *   audit.sentence.workspace_ownership_transferred = The workspace passed to a new owner
     *   audit.sentence.workspace_template_applied = {actor} set up the workspace from a template
     *   audit.sentence.workspace_template_examples_removed = {actor} removed the example content of a template
     *   audit.sentence.workspace_template_item_adopted = {actor} kept an example from a template as their own
     *   audit.sentence.workspace_template_plugin_turned_on = A template turned on {target}
     *   audit.target.api_key = an API key
     *   audit.target.connection = a connection
     *   audit.target.job = a background job
     *   audit.target.agent = an agent
     *   audit.target.person = a person
     *   audit.target.plugin = a plugin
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
     *   audit.target.problem_report = a problem report
     *   audit.target.webhook = a webhook
     *   audit.target.workspace = a workspace
     *   audit.sentence.calendar_visit_viewed = {actor} opened a visit record
     *   audit.sentence.calendar_visit_written = {actor} wrote a visit's notes
     *   audit.sentence.calendar_visit_finished = {actor} finished a visit
     *   audit.sentence.calendar_visit_corrected = {actor} added a correction to a visit
     *   audit.sentence.calendar_visit_file_added = {actor} added a file to a visit
     *   audit.sentence.calendar_visit_file_read = {actor} opened a file on a visit
     *   audit.sentence.calendar_deposit_refunded = {actor} refunded the deposit on a booking
     *   audit.sentence.tenant_handle_changed = {actor} changed the workspace handle
     *   audit.sentence.form_guided_changed = {actor} changed how a form is filled in step by step
     *   audit.sentence.form_suggestions_changed = {actor} changed the suggested answers of a form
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
        'problem_report.answered' => '{actor} answered problem report {target}',
        'problem_report.passed_on' => '{actor} passed on problem report {target} to the platform administrators',
        'problem_report.status_changed' => '{actor} changed the status of problem report {target}',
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
        'accounting.tax_code.archived' => '{actor} archived a sales tax rate',
        'accounting.year.reopened' => '{actor} opened a closed year again',
        'agent.archived' => '{actor} archived agent {target}',
        'agent.paused' => '{actor} paused agent {target}',
        'agent.proposal.came_back' => 'A suggestion {actor} had approved was not done, and waits for an answer again',
        'agent.proposal.decline_undone' => '{actor} took back declining a suggestion',
        'agent.proposal.held' => '{actor} approved a suggestion, to be done after a short wait',
        'agent.proposal.taken_back' => '{actor} took back approving a suggestion',
        'agent.question.answered' => '{actor} answered an assistant’s question',
        'agent.question.asked' => '{actor} asked a question',
        'agent.question.taken_back' => '{actor} took back a question',
        'agent.restored' => '{actor} restored agent {target}',
        'agent.resumed' => '{actor} resumed agent {target}',
        'app_message.changed' => '{actor} changed a message shown in the apps',
        'app_message.created' => '{actor} created a message to show in the apps',
        'app_message.removed' => '{actor} removed a message shown in the apps',
        'app_version.removed' => '{actor} removed the version details of an app',
        'app_version.set' => '{actor} set the versions an app may use',
        'auth.2fa_recovery.check_recorded' => '{actor} noted how they checked who asked for a two-step recovery',
        'auth.2fa_recovery.first_approved' => '{actor} approved a two-step recovery. A second admin has to approve it too',
        'auth.device.exchange' => '{actor} signed in on a connected device',
        'auth.login.address_limited' => 'Sign-ins from one internet address were stopped for a while after too many tries',
        'auth.login.email_limited' => 'Sign-ins with one email address were stopped for a while after too many tries',
        'auth.login.profile_limited' => 'Sign-ins to one account were stopped for a while after too many tries',
        'auth.login.sso' => '{actor} signed in with an identity provider',
        'auth.logout_others' => '{actor} signed out everywhere else',
        'auth.native.cancelled' => '{actor} chose not to sign in to an app',
        'auth.native.code_issued' => '{actor} agreed to sign in to an app',
        'auth.native.exchange_refused' => 'A sign-in to an app was refused',
        'auth.native.exchanged' => 'An app finished signing somebody in',
        'auth.operator_link.failed' => 'A one-time sign-in link was refused',
        'auth.operator_link.issued' => '{actor} made a one-time sign-in link for a platform operator',
        'auth.operator_link.used' => 'A platform operator signed in with a one-time link',
        'auth.password_sign_in.forced_off' => '{actor} turned off password sign-in, though some operators had no other way in',
        'auth.session.kept' => '{actor} stayed signed in on this device after the other sessions ended',
        'auth.tenant_switch' => '{actor} switched to another workspace',
        'auth.tenant_switch.failure' => '{actor} could not switch to another workspace',
        'auth.whity_id.checked' => '{actor} checked the connection to Whity ID',
        'auth.whity_id.connected' => '{actor} connected Whity ID',
        'auth.whity_id.disconnected' => '{actor} disconnected Whity ID',
        'away.ended' => '{actor} came back from being away',
        'away.started' => '{actor} set the days they are away and who decides for them',
        'billing.access_refreshed' => 'What the plan of {target} allows was checked again',
        'billing.cash_payment_recorded' => '{actor} recorded a cash payment',
        'billing.cash_payment_voided' => '{actor} cancelled a cash payment',
        'billing.refunded' => '{actor} asked for a payment to be refunded',
        'calendar.desk.staff_late' => '{actor} moved bookings because a member of staff is running late',
        'calendar.desk.status' => '{actor} changed where a visit stands',
        'code_plugin.access_changed' => '{actor} changed which workspaces may use {target}',
        'code_plugin.disabled' => '{actor} turned off {target} in the workspace',
        'code_plugin.enabled' => '{actor} turned on {target} in the workspace',
        'code_plugin.trial_started' => '{actor} started a trial of {target}',
        'contact.address_confirmed' => '{actor} confirmed that an email address belongs to a contact',
        'contact.linked' => '{actor} linked a contact to a person’s account',
        'contact.unlinked' => '{actor} unlinked a contact from a person’s account',
        'customer_area.contact_linked' => '{actor} was matched to their contact by a confirmed email address',
        'customer_area.left' => '{actor} left the customer area',
        'data_type.delete' => '{actor} deleted a record for good',
        'data_type.restore' => '{actor} restored a record',
        'data_type.retire' => '{actor} archived a record',
        'data_type.trash' => '{actor} moved a record to the trash',
        'document.route.handed_over' => '{actor} handed a step of an approval to somebody else',
        'documents.agent_request.created' => '{actor} asked an agent to work on a document',
        'documents.agent_request.done' => '{actor} finished the work asked for on a document',
        'documents.agent_request.failed' => '{actor} could not do the work asked for on a document',
        'documents.agent_request.stopped' => '{actor} stopped the work of an agent on a document',
        'documents.saved_block.archived' => '{actor} archived a saved block',
        'documents.saved_block.created' => '{actor} saved a block to use again',
        'documents.saved_block.updated' => '{actor} changed a saved block',
        'documents.suggestion.accepted' => '{actor} accepted a suggested change',
        'documents.suggestion.rejected' => '{actor} rejected a suggested change',
        'feed.disabled' => '{actor} turned off data feeds',
        'feed.enabled' => '{actor} turned on data feeds',
        'feed.key.created' => '{actor} created a data feed key',
        'feed.key.revoked' => '{actor} revoked a data feed key',
        'feed.key.used' => 'A data feed key of {actor} was used',
        'form_submission.route_moved' => '{actor} moved a form answer to another approval',
        'forms.certificate_dates_set' => '{actor} set the dates on an issued document when it was approved',
        'forms.certificate_paper' => '{actor} noted whether a certificate is printed and signed',
        'forms.certificate_ready' => '{actor} told an applicant that their certificate is ready',
        'forms.responses_exported' => '{actor} exported the answers to a form',
        'forms.submission_withdrawn' => '{actor} withdrew a form answer',
        'goal.checked_in' => '{actor} wrote how a goal is going',
        'goal.closed' => '{actor} closed a goal',
        'goal.created' => '{actor} created a goal',
        'goal.updated' => '{actor} changed a goal',
        'identity.account_closed' => 'The Whity ID account of {target} was closed',
        'identity.account_deleted' => 'The Whity ID account of {target} was deleted',
        'identity.account_reopened' => 'The Whity ID account of {target} was opened again',
        'kpi.created' => '{actor} created a KPI',
        'kpi.hidden_again' => '{actor} stopped showing a KPI to everyone',
        'kpi.shown_to_all' => '{actor} showed a KPI to everyone',
        'kpi.targets_changed' => '{actor} changed the targets of a KPI',
        'kpi.updated' => '{actor} changed a KPI',
        'kpi_calendar.created' => '{actor} created a calendar of KPI periods',
        'kpi_calendar.removed' => '{actor} removed a calendar of KPI periods',
        'kpi_calendar.synced' => 'A plugin updated a calendar of KPI periods',
        'kpi_calendar.updated' => '{actor} changed a calendar of KPI periods',
        'mcp.app.ask_first_changed' => '{actor} changed whether a connected AI app asks before it changes anything',
        'mcp.ask_first_required_changed' => '{actor} changed whether every AI app has to ask before it changes anything',
        'mcp.change.approved_in_chat' => '{actor} approved a change in the chat with AI app {target}',
        'mcp.token.ask_first_changed' => '{actor} changed whether an AI app with a personal key asks before it changes anything',
        'mcp.workspace.chosen' => '{actor} chose this workspace for a connected AI app',
        'mcp.workspace.refused' => 'A connected AI app was stopped because it meant another workspace',
        'membership.contact_email.removed' => 'A contact email was removed because its owner removed it from Whity ID',
        'plan.addon_granted' => '{actor} gave the workspace an add-on',
        'plan.addon_revoked' => '{actor} took an add-on away from the workspace',
        'plugin.agent_context.granted' => '{actor} allowed {target} to guide AI agents',
        'plugin.agent_context.refused' => '{target} may not guide AI agents, because Whity has not checked it',
        'plugin.agent_context.revoked' => '{actor} no longer allows {target} to guide AI agents',
        'plugin.core_grant_approve' => '{actor} allowed {target} to give a role permissions',
        'plugin.core_grant_revoke' => '{actor} took back permissions {target} gave a role',
        'plugin.installed' => '{actor} installed {target}',
        'plugin.mark.granted' => '{target} is marked as checked by Whity',
        'plugin.mark.refused' => 'The proof that Whity checked {target} was refused',
        'plugin.mark.revoked' => 'Whity withdrew its mark from a version of {target}',
        'plugin.purged' => 'What {target} had kept was deleted for good',
        'plugin.reinstalled' => '{actor} brought back {target}',
        'plugin.revocations.applied' => 'The list of withdrawn plugin versions was updated',
        'plugin.revocations.refused' => 'A list of withdrawn plugin versions was refused',
        'plugin.role_approve' => '{actor} approved role {target} for a plugin',
        'plugin.uninstalled' => '{actor} uninstalled {target}',
        'plugin.update.refused' => '{actor} tried to update {target} to a version Whity has withdrawn',
        'plugin.update.rejected' => '{actor} turned down an update of {target}',
        'plugin.update.waiting' => 'An update of {target} asks for more, and waits for approval',
        'plugin.updated' => '{actor} updated {target}',
        'plugin.upload.rejected' => '{actor} tried to upload {target}, and it was refused',
        'plugin.upload.staged' => '{actor} uploaded {target}. It stays off until somebody turns it on',
        'plugin_store.checkout' => '{actor} went to the plugin store to buy a plugin',
        'plugin_store.connected' => '{actor} connected the plugin store',
        'plugin_store.disconnected' => '{actor} disconnected the plugin store',
        'public_form_key.changed' => '{actor} changed a key for forms on other sites',
        'public_form_key.issued' => '{actor} created a key for forms on other sites',
        'public_form_key.revoked' => '{actor} revoked a key for forms on other sites',
        'route.opinion_answered' => '{actor} gave the opinion they were asked for',
        'route.opinion_cancelled' => '{actor} no longer needs an opinion they asked for',
        'route.opinion_note_edited' => '{actor} changed a note from an opinion before passing it on',
        'route.opinion_note_kept' => '{actor} kept a note from an opinion',
        'route.opinion_note_removed' => '{actor} left out a note from an opinion',
        'route.opinion_requested' => '{actor} asked somebody for an opinion',
        'settings.public_forms_bot_check_changed' => '{actor} changed the robot check on public forms',
        'taskaat.connected' => '{actor} connected Taskaat',
        'taskaat.disconnected' => '{actor} disconnected Taskaat',
        'tenant_plugin.activated' => '{actor} put a version of {target} to use',
        'tenant_plugin.automations_switched' => '{actor} turned the automations of {target} on or off',
        'tenant_plugin.disabled' => '{actor} turned off {target}',
        'tenant_plugin.enabled' => '{actor} turned on {target}',
        'tenant_plugin.installed' => '{actor} installed {target} from the store',
        'tenant_plugin.publish_refused' => '{actor} tried to publish {target}, and it was refused',
        'tenant_plugin.published' => '{actor} published a version of {target}',
        'tenant_record.created' => '{actor} added a record in a plugin',
        'tenant_record.deleted' => '{actor} deleted a record in a plugin',
        'tenant_record.moved' => '{actor} moved a record in a plugin to another state',
        'tenant_record.updated' => '{actor} changed a record in a plugin',
        'workspace.owner_added' => '{target} became an owner of the workspace',
        'workspace.owner_left' => '{actor}, an owner, left the workspace',
        'workspace.owner_needed' => 'The workspace has no owner, because the last one’s account was deleted',
        'workspace.owner_promoted' => '{target} became the owner, because the last owner’s account was deleted',
        'workspace.owner_removed' => '{target} is no longer an owner of the workspace',
        'workspace.ownership_offer_cancelled' => '{actor} took back an offer to own the workspace',
        'workspace.ownership_offer_declined' => '{actor} declined to own the workspace',
        'workspace.ownership_offered' => '{actor} offered {target} to own the workspace',
        'workspace.ownership_transferred' => 'The workspace passed to a new owner',
        'workspace_template.applied' => '{actor} set up the workspace from a template',
        'workspace_template.examples_removed' => '{actor} removed the example content of a template',
        'workspace_template.item_adopted' => '{actor} kept an example from a template as their own',
        'workspace_template.plugin_turned_on' => 'A template turned on {target}',
        'form.guided_changed' => '{actor} changed how a form is filled in step by step',
        'form.suggestions_changed' => '{actor} changed the suggested answers of a form',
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

    /** Events told by how they ended, which their row says as `result` (WHIT-2159). */
    private const BY_RESULT = [
        'plugin.upload' => ['staged' => 'plugin.upload.staged', 'rejected' => 'plugin.upload.rejected'],
    ];

    /**
     * The action whose words fit this row: the event's own, or those of how it ended.
     *
     * @param array<string, mixed> $metadata
     */
    public static function wordsFor(string $action, array $metadata): string
    {
        $result = $metadata['result'] ?? null;

        return is_string($result) ? self::BY_RESULT[$action][$result] ?? $action : $action;
    }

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
