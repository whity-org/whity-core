<?php

declare(strict_types=1);

namespace Whity\Core\Tenant;

/**
 * Which columns "Download everything" writes (WHIT-1367, design section 36,
 * MW.5), for every table {@see WorkspaceData} exports.
 *
 * This is a list of what is ALLOWED. A column that isn't named here never
 * reaches an export, so a new one stays out until somebody has looked at it.
 * WorkspaceDataTest fails until every column of an exported table is either
 * allowed here or withheld with a reason. Never put a password, key, token or
 * their hash in COLUMNS.
 */
final class WorkspaceExportColumns
{
    /** @var array<string, string> table => its columns, separated by a space. `tenant_id` is never written. */
    private const COLUMNS = [
        'acc_accounts' => 'id parent_id code name names type subtype is_group role allows_manual ou_id currency is_seeded owner_plugin sort_order archived_at '
            . 'created_at updated_at',
        'acc_allocations' => 'id invoice_id credit_invoice_id payment_id amount_minor allocated_on entry_id reversed_at created_by_profile_id created_at',
        'acc_books' => 'id base_currency currency_fixed_at tax_pack year_start_month lock_date chain_entry_id chain_hash created_at updated_at stock_in_books '
            . 'stock_cutover_at',
        'acc_entries' => 'id journal_id period_id number entry_date memo source_type source_id reverses_entry_id currency total_minor posted_by_profile_id agent_id '
            . 'on_behalf_of_profile_id prev_hash hash posted_at',
        'acc_fiscal_years' => 'id starts_on ends_on status closing_entry_id created_at',
        'acc_invoice_lines' => 'id invoice_id line_no variant_id unit_id description quantity quantity_decimals unit_price_minor discount_bp net_minor tax_code_id tax_minor '
            . 'total_minor account_id ou_id credits_line_id',
        'acc_invoice_sends' => 'id invoice_id sent_to language document_id attached sent_by_profile_id agent_principal_id sent_at',
        'acc_invoices' => 'id kind number supplier_number contact_id issue_date supply_date due_date payment_terms_days status currency rate_num rate_den '
            . 'prices_include_tax subtotal_minor discount_minor tax_minor total_minor paid_minor credited_minor credits_invoice_id entry_id document_id '
            . 'route_id payment_link_ref einvoice_status einvoice_uuid einvoice_ref einvoice_qr einvoice_counter einvoice_message notes external_ref '
            . 'quote_id issued_at issued_by_profile_id created_by_profile_id agent_id on_behalf_of_profile_id owner_plugin created_at updated_at '
            . 'claimant_profile_id receipt_stored_file_id deal_id sales_order_id',
        'acc_journals' => 'id code name names kind default_account_id owner_plugin archived_at created_at updated_at',
        'acc_lines' => 'id entry_id line_no account_id period_id entry_date debit_minor credit_minor currency amount_minor rate_num rate_den contact_id ou_id '
            . 'tax_code_id tax_base_minor description source_line_type source_line_id',
        'acc_manual_entries' => 'id journal_id entry_date memo status entry_id route_id created_by_profile_id agent_id on_behalf_of_profile_id created_at updated_at',
        'acc_manual_entry_lines' => 'id manual_entry_id line_no account_id debit_minor credit_minor contact_id ou_id description',
        'acc_payments' => 'id direction number contact_id paid_on amount_minor currency rate_num rate_den method account_id from_account_id reference cheque_number '
            . 'cheque_bank cheque_due_on cheque_status fee_minor status notes entry_id deposit_entry_id bounce_entry_id external_ref created_by_profile_id '
            . 'agent_id on_behalf_of_profile_id owner_plugin created_at updated_at',
        'acc_periods' => 'id fiscal_year_id starts_on ends_on status closed_at closed_by_profile_id reopened_at reopened_by_profile_id reopen_reason created_at',
        'acc_tax_codes' => 'id code name names pack direction rate_bp treatment category account_id return_box einvoice_category valid_from valid_to is_seeded '
            . 'owner_plugin archived_at created_at',
        'agent_actions' => 'id agent_principal_id on_behalf_of_profile_id proposal_id tool summary permissions undo_window_seconds undoable_until status '
            . 'undone_by_profile_id undone_at created_at',
        'agent_assignments' => 'id agent_id profile_id grant_modes revoked_at updated_by_profile_id created_at updated_at last_active_at',
        'agent_proposals' => 'id agent_principal_id on_behalf_of_profile_id tool scope permissions summary undo_window_seconds status decided_by_profile_id decided_at '
            . 'expires_at created_at decline_reason',
        'agents' => 'id slug name name_ar role role_ar instructions instructions_ar tone language toolsets grant_template preset_key preset_version status '
            . 'created_by_profile_id updated_by_profile_id created_at updated_at paused_at paused_by_profile_id may_read features notify_by_email',
        'ai_usage' => 'id provider model key_source purpose agent_id profile_id input_tokens output_tokens cache_read_tokens cache_write_tokens created_at',
        'audit_log' => 'id actor_user_id action target_type target_id metadata ip_address created_at actor_kind agent_principal_id on_behalf_of_profile_id',
        'away_periods' => 'id profile_id delegate_profile_id starts_on back_on covers message ended_at created_at updated_at',
        'calendar_booking_resources' => 'id booking_id resource_id part blocks_from blocks_until',
        'calendar_booking_services' => 'id booking_id service_id profile_id room_id position starts_at ends_at blocks_from blocks_until price_minor created_at',
        'calendar_bookings' => 'id service_id profile_id customer_profile_id customer_name customer_email customer_phone customer_note starts_at ends_at blocks_from '
            . 'blocks_until status hold_expires_at source price_minor currency payment_ref manage_token_expires_at reminder_due_at reminder_sent_at '
            . 'created_by_profile_id cancelled_by cancel_reason cancelled_at created_at updated_at room_id checked_in_at suggested_at ics_sequence '
            . 'contact_id overlap_ok overlap_before_guard confirmed_by_customer_at payment_intent_id attendance attendance_at attendance_by_profile_id '
            . 'attendance_auto cancel_kind started_at finished_at late_minutes late_marked_at deposit_minor deposit_paid_at deposit_refunded_at '
            . 'deposit_refunded_by_profile_id deposit_refund_ref late_moved_at',
        'calendar_commission_close_lines' => 'id close_id profile_id currency bookings sales_minor commission_minor',
        'calendar_commission_closes' => 'id period_start period_end closed_by_profile_id closed_at expense_ref booked_at',
        'calendar_commission_rates' => 'id profile_id service_id percent_bp updated_at updated_by_profile_id',
        'calendar_event_people' => 'id event_id profile_id role response responded_at created_at',
        'calendar_events' => 'id profile_id title notes starts_at ends_at all_day busy status external_ref created_by_profile_id created_at updated_at kind room_id '
            . 'location meeting_id legacy_ref ics_uid ics_sequence reminder_due_at reminder_sent_at',
        'calendar_no_show_resets' => 'id customer_key cleared_at cleared_by_profile_id',
        'calendar_plan_steps' => 'id plan_id position service_id gap_min_days gap_max_days booking_id',
        'calendar_plan_templates' => 'id service_id title steps created_at updated_at',
        'calendar_plans' => 'id contact_id profile_id title status created_by_profile_id created_at updated_at',
        'calendar_resources' => 'id name unit_id active sort_order created_at updated_at kind group_key',
        'calendar_service_forms' => 'id service_id form_id fill_when who is_required sort_order',
        'calendar_service_resources' => 'id service_id resource_id group_key sort_order',
        'calendar_service_staff' => 'id service_id profile_id created_at duration_minutes buffer_after_minutes price_minor',
        'calendar_services' => 'id name description duration_minutes buffer_before_minutes buffer_after_minutes price_minor currency bookable_online active sort_order '
            . 'created_at updated_at room_id needs_approval item_id deposit_kind deposit_value',
        'calendar_shared_categories' => 'id seed_key names colour closes position archived_at created_at updated_at',
        'calendar_shared_events' => 'id ou_id category_id titles notes start_date end_date start_time end_time created_by_profile_id updated_by_profile_id created_at updated_at',
        'calendar_staff' => 'id profile_id bookable sort_order created_at updated_at unit_id',
        'calendar_visit_corrections' => 'id visit_id body author_profile_id created_at',
        'calendar_visit_files' => 'id booking_id stored_file_id created_by_profile_id created_at',
        'calendar_visit_notes' => 'id booking_id body author_profile_id created_at updated_at finished_at finished_by_profile_id',
        'calendar_waitlist' => 'id contact_id customer_name customer_email customer_phone service_id profile_id date_from date_to times note language source status '
            . 'booking_id created_by_profile_id created_at updated_at',
        'calendar_waitlist_offers' => 'id waitlist_id service_id profile_id starts_at expires_at status booking_id offered_by_profile_id created_at decided_at',
        'calendar_walkins' => 'id name phone service_id preferred_profile_id note status added_at added_by_profile_id assigned_at assigned_profile_id booking_id contact_id '
            . 'left_at legacy_id',
        'calendar_working_hours' => 'id profile_id weekday start_time end_time created_at',
        'cat_addon_groups' => 'id name names currency min_choices max_choices created_at updated_at',
        'cat_addons' => 'id group_id name names price_minor variant_id variant_steps is_default available position',
        'cat_categories' => 'id name names position created_at updated_at',
        'cat_listing_groups' => 'id listing_id group_id position',
        'cat_listings' => 'id platform_id item_id variant_id names description price_minor currency tax_code status sell_by min_steps max_steps when_out pricing_key '
            . 'category_id position published_at archived_at created_by_profile_id owner_plugin created_at updated_at',
        'cat_media' => 'id listing_id stored_file_id alt position created_at',
        'chat_attachments' => 'id conversation_id message_id uploaded_by_profile_id kind width height duration_ms transcript created_at stored_file_id',
        'chat_blocked_senders' => 'id channel address address_key name reported_spam blocked_by_profile_id created_at',
        'chat_bots' => 'kind enabled settings updated_by_profile_id updated_at',
        'chat_channel_events' => 'id conversation_id event created_by_profile_id created_at',
        'chat_members' => 'id conversation_id profile_id agent_id works_for_profile_id reads reads_after_message_id actions added_by_profile_id last_read_message_id '
            . 'joined_at removed_at removed_by_profile_id unread_from_id',
        'chat_message_reactions' => 'message_id profile_id emoji created_at',
        'chat_participants' => 'id conversation_id profile_id role added_by reads_after_message_id last_read_message_id joined_at left_at',
        'chat_poll_votes' => 'message_id profile_id option_index created_at',
        'chats' => 'conversation_id type direct_key link_type link_id link_label created_by_profile_id created_at closed_at topic channel_name visibility '
            . 'posting is_general is_default archived_at',
        'company_stamp_holders' => 'id stamp_id profile_id role_id created_at',
        'company_stamps' => 'id name legal_name image image_hash created_by_profile_id created_at updated_at archived_at',
        'connections' => 'id profile_id provider plugin name status auth_kind scopes account_id account_label last_error attention_since last_sync_at disconnected_at '
            . 'created_at updated_at',
        'contacts' => 'id is_customer is_supplier name contact_person email mobile phone tax_number payment_terms address notes profile_id created_by_profile_id '
            . 'archived_at created_at updated_at kind company_id job_title website owner_profile_id link_waits_since',
        'convening_bodies' => 'id body_key name ou_id description is_active created_at updated_at',
        'convening_body_members' => 'id body_id profile_id member_role joined_at left_at',
        'conversation_contacts' => 'id channel address_key conversation_id contact_id created_at updated_at',
        'conversations' => 'id channel subject status assigned_profile_id customer_profile_id contact_name contact_address last_message_at last_inbound_at created_at '
            . 'updated_at closed_at kind',
        'crm_activities' => 'id kind deal_id contact_id lead_id subject body outcome direction duration_minutes occurred_at due_at done_at assignee_profile_id booking_id '
            . 'taskaat_task_ref mentions created_by_profile_id agent_id on_behalf_of_profile_id owner_plugin edited_at deleted_at created_at updated_at',
        'crm_deal_contacts' => 'id deal_id contact_id role position created_at',
        'crm_deal_moves' => 'id deal_id from_pipeline_id to_pipeline_id from_stage_id to_stage_id from_status to_status value_minor currency lost_reason_id '
            . 'moved_by_profile_id agent_id on_behalf_of_profile_id moved_at',
        'crm_deals' => 'id number title pipeline_id stage_id status value_minor currency probability_bp expected_close_on owner_profile_id contact_id company_id '
            . 'lead_id source lost_reason_id lost_note closed_at closed_by_profile_id stage_entered_at last_activity_at next_activity_at rank '
            . 'created_by_profile_id agent_id on_behalf_of_profile_id external_ref owner_plugin archived_at created_at updated_at quiet_told_at '
            . 'win_route_id win_value_minor',
        'crm_leads' => 'id name company_name email mobile phone interest estimated_value_minor currency source source_ref status owner_profile_id disqualify_reason '
            . 'contact_id deal_id converted_at converted_by_profile_id created_by_profile_id agent_id on_behalf_of_profile_id external_ref owner_plugin '
            . 'archived_at created_at updated_at',
        'crm_lost_reasons' => 'id name names position archived_at created_at',
        'crm_pipelines' => 'id name names position is_default currency owner_plugin archived_at created_at updated_at',
        'crm_stages' => 'id pipeline_id name names position probability_bp stale_after_days archived_at created_at updated_at',
        'custom_field_definitions' => 'id record_type field_key label kind options_json show_in_list is_required edit_permission sort_order created_by_profile_id archived_at '
            . 'created_at updated_at owner_plugin',
        'custom_field_values' => 'id field_id record_type record_id value_json value_text updated_at',
        'customer_signups' => 'id email display_name status profile_id expires_at verified_at decided_at decided_by created_at contact_id referral_code',
        'document_artifacts' => 'id document_id rendered_by rendered_at pages stored_file_id',
        'document_comment_threads' => 'id source_id anchor_block_id quote created_by_profile_id resolved_by_profile_id resolved_at created_at updated_at',
        'document_comments' => 'id thread_id created_by_profile_id actor_kind agent_principal_id on_behalf_of_profile_id body mentions created_at edited_at',
        'document_qr_tokens' => 'id document_id issued_by issued_at revoked_at revoked_by revoked_reason',
        'document_route_edges' => 'id route_id from_step_id to_step_id verdict created_at',
        'document_route_events' => 'id document_id route_id step_id actor_profile_id action from_ou_id to_ou_id note occurred_at verdict withdrawal subject_version content_hash '
            . 'to_author resume_from prev_hash entry_hash entry_body on_behalf_of_profile_id',
        'document_route_recipients' => 'id document_id route_id step_id profile_id ou_id parent_recipient_id created_by_event_id closed_by_event_id created_at role',
        'document_route_step_effects' => 'id step_id position effect_kind effect_config created_at',
        'document_route_steps' => 'id route_id position rule_kind rule_config label created_at decision decision_quorum satisfied_by kind allow_send_back sign_capacity '
            . 'sign_on_behalf_of final_template_id inputs exclude_named_in left_out stamp_id opinion_role_id opinion_days first_act_closes',
        'document_route_template_edges' => 'id template_id from_step_id to_step_id verdict created_at',
        'document_route_template_steps' => 'id template_id position rule_kind rule_config label decision decision_quorum canvas_x canvas_y created_at satisfied_by allow_send_back kind '
            . 'final_template_id inputs exclude_named_in opinion_role_id opinion_days first_act_closes',
        'document_route_templates' => 'id name description created_by created_at updated_at guided_review certificate_by_hand',
        'document_routes' => 'id document_id title created_by created_at template_id template_name subject_type subject_id superseded_by_route_id',
        'document_source_files' => 'id source_id uploaded_by_profile_id created_at stored_file_id',
        'document_source_versions' => 'id source_id version title page blocks published_by_profile_id published_at own_fields theme theme_resolved',
        'document_sources' => 'id kind title lang default_view full_width page record_type blocks draft_version published_version scope required_permission created_by '
            . 'owner_ou_id updated_by created_at updated_at own_fields starter_key legacy_template_id theme numbering public_name',
        'document_suggestions' => 'id source_id kind summary request permission routine_id created_by_profile_id actor_kind agent_principal_id on_behalf_of_profile_id '
            . 'base_version patch status decided_by_profile_id decided_at created_at updated_at',
        'document_themes' => 'id theme_key name name_ar extends tokens version created_by updated_by archived_at created_at updated_at',
        'documents' => 'id document_template_id template_name title origin_ou_id created_by created_at variable_data document_source_id document_source_version '
            . 'origin_key withdrawn_at withdrawn_by number number_pattern number_assigned_at record_type record_id slot supersedes_id revision '
            . 'revision_reason',
        'entity_tags' => 'entity_type entity_id tag_id created_at',
        'external_links' => 'id connection_id record_type whity_id external_id external_version whity_version last_direction last_seen_at created_at updated_at',
        'form_fields' => 'id form_id field_key field_type label help_text is_required options validation prefill_source section_key position created_at updated_at '
            . 'visible_when suggestions',
        'form_guided_runs' => 'id form_id profile_id assigned shown share excluded switches switched_step furthest_step active_seconds opened_at last_seen_at started_at '
            . 'submitted_at submitted_in suggestions_kept suggestions_changed',
        'form_submissions' => 'id form_id form_version submitted_by_profile_id document_id data submitted_at created_at reference withdrawn_at withdrawn_by_profile_id route_waits_since '
            . 'booking_id contact_id',
        'form_uploads' => 'id form_id uploaded_by_profile_id created_at claimed_at submission_id stored_file_id',
        'forms' => 'id form_key name description status version route_template_id created_by_profile_id created_at updated_at public_enabled public_slug '
            . 'public_opens_at public_closes_at public_enabled_at public_enabled_by_profile_id sections submit_label reference_format open_to_members '
            . 'members_opened_at members_opened_by_profile_id title banner public_requires_sign_in final_template_id final_document_to_applicant '
            . 'document_left_out reference_assign public_alias guided_fill guided_share sent_back_email approved_email draft_reminders_since usual_answer_days',
        'goal_snapshots' => 'id goal_id on_date progress verdict created_at',
        'goal_updates' => 'id goal_id kind author_profile_id person_view body hand_progress counted_verdict field old_value new_value created_at',
        'goals' => 'id title reason level ou_id person_profile_id owner_profile_id parent_id period_from period_to progress_from kpi_id start_amount '
            . 'target_amount hand_progress hand_by_profile_id hand_at check_in_every reminded_on state result lesson final_progress final_verdict '
            . 'closed_by_profile_id closed_at created_by_profile_id created_at updated_at',
        'identity_providers' => 'id provider_key display_name client_id issuer discovery_url scopes domain enabled created_at updated_at display_names icon_url',
        'import_source_links' => 'id source file external_id entity_type entity_id job_id created_at',
        'inv_barcodes' => 'id variant_id unit_id code symbology created_at',
        'inv_categories' => 'id parent_id name names archived_at created_at updated_at',
        'inv_costs' => 'variant_id quantity value_minor currency updated_at',
        'inv_item_units' => 'id item_id unit_id num den purpose is_default created_at',
        'inv_items' => 'id name names description kind category_id base_unit_id tracking expires shelf_life_days sale_price_minor purchase_price_minor currency '
            . 'tax_category image_file_id owner_plugin created_by_profile_id archived_at created_at updated_at',
        'inv_levels' => 'id variant_id location_id lot_id on_hand reserved last_move_id updated_at',
        'inv_locations' => 'id parent_id kind virtual_role name names code ou_id address is_active sort_order created_at updated_at',
        'inv_lots' => 'id variant_id code is_serial made_on expires_on supplier_contact_id notes warned_on expired_on_notice created_at updated_at',
        'inv_moves' => 'id variant_id lot_id from_location_id to_location_id quantity entered_unit_id entered_quantity unit_cost_minor currency source_type '
            . 'source_id source_line_id reason_code note batch_key reverses_move_id posted_by_profile_id agent_id on_behalf_of_profile_id occurred_at '
            . 'posted_at value_minor',
        'inv_operation_lines' => 'id operation_id variant_id lot_id quantity entered_unit_id entered_quantity expected_quantity counted_at counted_by_profile_id '
            . 'received_quantity reason_code note value_minor sort_order created_at updated_at order_line_id lot_code expires_on made_on',
        'inv_operations' => 'id kind number status from_location_id to_location_id category_id reason_code note is_blind value_minor currency route_id batch_key '
            . 'sent_batch_key source_plugin created_by_profile_id agent_id on_behalf_of_profile_id done_by_profile_id occurred_at submitted_at sent_at '
            . 'done_at cancelled_at created_at updated_at order_id',
        'inv_order_lines' => 'id order_id variant_id unit_id quantity entered_quantity done_quantity price_minor discount_bp tax_bp line_total_minor is_closed note '
            . 'sort_order created_at updated_at',
        'inv_orders' => 'id kind number status contact_id location_id expected_on currency subtotal_minor tax_minor total_minor notes external_ref route_id '
            . 'document_id payment_status source_plugin created_by_profile_id agent_id on_behalf_of_profile_id approved_by_profile_id submitted_at '
            . 'approved_at done_at cancelled_at created_at updated_at',
        'inv_reasons' => 'id code name names direction is_waste is_seeded sort_order archived_at created_at updated_at',
        'inv_reorder_rules' => 'id variant_id location_id min_quantity order_up_to supplier_contact_id lead_days is_active is_below below_since created_at updated_at',
        'inv_reservations' => 'id variant_id location_id lot_id quantity source_type source_id source_line_id status expires_at created_by_profile_id created_at updated_at',
        'inv_supplier_items' => 'id variant_id contact_id supplier_sku unit_id price_minor currency min_quantity lead_days is_preferred created_at updated_at',
        'inv_units' => 'id code name names dimension decimals to_base_num to_base_den is_seeded archived_at created_at updated_at',
        'inv_variants' => 'id item_id sku options sale_price_minor purchase_price_minor sort_order archived_at created_at updated_at',
        'invitations' => 'id email role_id ou_id status invited_by expires_at accepted_at revoked_at created_at updated_at kind annotations contact_id chat_list_id link_shown',
        'invoice_lines' => 'id invoice_id position description quantity unit_amount_minor subtotal_minor discount_minor tax_rate_bp tax_minor total_minor created_at',
        'invoices' => 'id profile_id number series status currency subtotal_minor discount_minor tax_minor total_minor tax_rate_bp tax_label tax_inclusive '
            . 'seller_name seller_address seller_tax_id buyer_name buyer_address buyer_tax_id plan_id promotion_id period_start period_end issued_at due_at '
            . 'paid_at voided_at void_reason notes created_at updated_at',
        'kpi_period_calendars' => 'id calendar_key plugin name names created_at updated_at',
        'kpi_periods' => 'id calendar_id period_key name names starts_on ends_on created_at updated_at',
        'kpi_targets' => 'id kpi_id by_date amount created_by_profile_id created_at',
        'kpi_values' => 'id kpi_id period_from period_to amount source while_running other_currencies note author_profile_id replaces_id replaced_at recorded_at',
        'kpis' => 'id name names description source metric_key data_permission unit currency direction cadence for_branch ou_id owner_profile_id shown_to_all '
            . 'last_night_on last_tried_at count_failed archived_at created_by_profile_id created_at updated_at period_calendar_id for_ou',
        'learn_courses' => 'id handle title summary languages status settings created_by_profile_id created_at updated_at',
        'learn_enrolments' => 'id course_id contact_id group_ref status started_at ended_at created_at updated_at',
        'learn_facet_values' => 'id facet_id key name position created_at updated_at',
        'learn_facets' => 'id course_id key name position created_at updated_at',
        'learn_item_facet_values' => 'item_id facet_value_id',
        'learn_item_skills' => 'item_id skill_id',
        'learn_item_state' => 'id contact_id item_id seen last_correct flagged struck version updated_at',
        'learn_item_versions' => 'id item_id version_no stimulus_id stem options answer_key explanation key_point refs difficulty est_seconds origin created_by_profile_id approved_by_profile_id approved_at created_at',
        'learn_items' => 'id course_id uid type_key status current_version_id source source_ref created_at updated_at',
        'learn_responses' => 'id client_uuid session_id contact_id course_id item_id item_version_id answer correct client_correct seconds changed late answered_at received_at',
        'learn_sessions' => 'id client_uuid contact_id course_id mode filters item_version_ids time_limit_s time_used_s started_at timed_by state version submitted_at review_opened_at created_at updated_at',
        'learn_skills' => 'id course_id key title description position created_at updated_at',
        'learn_stimuli' => 'id course_id uid body media created_at updated_at',
        'learn_teachers' => 'id course_id profile_id group_ref created_at',
        'localized_texts' => 'id entity_type entity_id field language_code value created_at updated_at',
        'loy_accounts' => 'id program_id contact_id code balance lifetime next_expires_at next_expires last_entry_at created_at',
        'loy_entries' => 'id account_id kind points reward_id reward_names reverses_entry_id expires_at note subject_type subject_id external_ref ou_id '
            . 'created_by_profile_id created_at',
        'loy_programs' => 'id platform_id kind name names descriptions status earn_rules tiers points_expire_days created_by_profile_id created_at updated_at',
        'loy_rewards' => 'id program_id name names cost_points archived_at created_at updated_at',
        'meeting_agenda_items' => 'id meeting_id position title document_id notes created_at',
        'meeting_attendees' => 'id meeting_id profile_id attendee_name capacity note recorded_at recorded_by_profile_id',
        'meeting_decisions' => 'id meeting_id agenda_item_id decision_number verdict rationale decided_at recorded_by_profile_id route_id route_event_id',
        'meeting_invitations' => 'id meeting_id profile_id status sent_at responded_at',
        'meetings' => 'id body_id meeting_number title scheduled_at held_at location status created_by_profile_id created_at',
        'memberships' => 'id profile_id role_id ou_id is_primary status created_at kind rejected_at contact_email added_to_existing',
        'messages' => 'id conversation_id kind author_profile_id by_agent source body_text body_html external_id in_reply_to status status_detail '
            . 'attachments_not_shown send_after sent_at created_at chat_meta reply_to_message_id thread_root_id in_chat edited_at deleted_at pinned_at '
            . 'pinned_by_profile_id changed_at channel channel_address client_id',
        'notification_templates' => 'id type channel locale subject body_text body_html created_at updated_at',
        'opening_hours' => 'id subject_type subject_id weekday on_date opens closes note created_at',
        'organizational_units' => 'id parent_id name slug description created_at ou_type_id name_language updated_at time_zone',
        'ou_role_assignments' => 'id ou_id role_id created_at',
        'ou_types' => 'id type_key label sort_order source created_at updated_at',
        'pay_events' => 'id intent_id gateway type amount_minor by_profile_id gateway_event_id payload_hash at',
        'pay_gateways' => 'id gateway enabled deposits created_at updated_at',
        'pay_intents' => 'id platform_id reference gateway gateway_ref subject_type subject_id contact_id description amount_minor captured_minor refunded_minor '
            . 'currency capture_mode state capture_by expires_at instructions outcome problem created_by_profile_id created_at updated_at',
        'pay_refunds' => 'id intent_id amount_minor reason by_profile_id gateway_ref outside state created_at updated_at',
        'payment_transactions' => 'id invoice_id provider status amount_minor currency failure_reason occurred_at recorded_by_profile_id note created_at updated_at',
        'permission_delegations' => 'id grantee_type grantee_id permission ou_id granted_at revoked_at grantor_profile_id expires_at revoked_by_profile_id',
        'persons' => 'id display_name birth_date deceased notes created_at profile_id',
        'platform_applications' => 'id platform_id platform_vendor_id applicant_profile_id form_submission_id answers outcome reason decided_at decided_by_profile_id created_at',
        'platform_categories' => 'id platform_id parent_id key name sort created_at updated_at fields',
        'platform_customers' => 'id platform_id profile_id status joined_at marketing_consent_at share_consent updated_at',
        'platform_plans' => 'id platform_id key name price_minor currency interval limits commission_rule_id sort archived_at created_at updated_at',
        'platform_rules' => 'id platform_id key value effective_from created_by_profile_id created_at',
        'platform_subscriptions' => 'id platform_id platform_vendor_id plan_id status paid renews paid_until started_by_profile_id created_at updated_at',
        'platform_vendors' => 'id platform_id status plan_id category_ids commission_rule_id applied_at decided_at decided_by_profile_id reason created_at updated_at',
        'platforms' => 'id name status join_mode currency settings created_by_profile_id created_at updated_at',
        'plugin_cash_payments' => 'id plan_key quantity amount_minor currency receipt_number note paid_on period_start period_end recorded_by_profile_id recorded_at voided_at '
            . 'voided_by_profile_id void_reason reminder_sent_at',
        'plugin_manifest_versions' => 'id plugin_key version manifest hash notes published_by acting_for approved_by published_at',
        'plugin_records' => 'id plugin_key record_type state data created_by updated_by created_at updated_at',
        'promo_redemptions' => 'id rule_id subject_type subject_id profile_id contact_id amount_minor currency created_at voided_at',
        'promo_rules' => 'id platform_id kind name names code percent_bp amount_minor currency applies_to min_subtotal_minor starts_at ends_at max_uses '
            . 'max_per_customer funded_by vendor_share_bp paused archived_at created_by_profile_id created_at updated_at issued_to_profile_id source_type '
            . 'source_id single_use revoked_at',
        'prop_catalogs' => 'id name names currency round_to_minor reuse_share_bp credit_cap_bp care_bp archived_at created_by_profile_id owner_plugin created_at '
            . 'updated_at rate_margin_bp rate_step_minor rate_accounts',
        'prop_credit_uses' => 'id source_item_id item_id amount_minor created_at',
        'prop_groups' => 'id catalog_id key name names description position is_phase colour archived_at created_at updated_at',
        'prop_hour_suggestions' => 'id option_id from_version_id sample_count median_minutes suggested_minutes status decided_by_profile_id decided_at created_at',
        'prop_option_costs' => 'id version_id price_entry_id quantity quantity_note',
        'prop_option_links' => 'id version_id kind option_id',
        'prop_option_versions' => 'id option_id version name names summary includes excludes limits pricing default_minutes fixed_price_minor feature_key always_included '
            . 'published_at published_by_profile_id note created_by_profile_id agent_id created_at updated_at',
        'prop_options' => 'id catalog_id key group_id position current_version_id archived_at created_by_profile_id owner_plugin created_at updated_at',
        'prop_phase_quotes' => 'id proposal_id group_id position names totals quote_id accepted_at closed_at annex_document_id taskaat_project_ref created_at evidence seal '
            . 'seal_key_id paper_file_id delivered_at delivered_by_profile_id',
        'prop_price_checks' => 'id entry_id old_price_minor new_price_minor old_renewal_price_minor new_renewal_price_minor currency source_url checked_on '
            . 'checked_by_profile_id agent_id created_at',
        'prop_price_entries' => 'id provider item items unit price_minor currency free_quantity free_unit intro_months renewal_price_minor tier_group capacity capacity_unit '
            . 'source_url checked_on checked_by_profile_id note archived_at created_by_profile_id owner_plugin created_at updated_at',
        'prop_proposal_items' => 'id proposal_id option_id option_version_id group_id group_names position minutes adjust_reason credit_removed_reason added_by_rule '
            . 'feature_key list_price_minor reuse_of_item_id reuse_minor credit_minor price_minor phase_quote_id created_at updated_at taskaat_done_at',
        'prop_proposals' => 'id number title status catalog_id template_id cloned_from_id contact_id company_id deal_id currency rate_id rate_minor rules tax_category '
            . 'tax_bp net_minor tax_minor total_minor language valid_until terms payment_terms notes provider_quoted running_costs owner_plugin '
            . 'created_by_profile_id agent_id on_behalf_of_profile_id sent_by_profile_id submitted_at sent_at cancelled_at created_at updated_at '
            . 'document_id ask_signature deposit_bp cost_inputs change_of_id taskaat_claimed_at taskaat_problem setup',
        'prop_rates' => 'id catalog_id rate_minor currency status note approved_by_profile_id approved_at created_at period_from period_to costs costs_minor hours '
            . 'billable_minutes estimate margin_bp step_minor decided_by_profile_id decided_at',
        'prop_setup_links' => 'id template_id contact_id deal_id title language expires_at withdrawn_at answered_at proposal_id created_by_profile_id created_at updated_at',
        'prop_templates' => 'id catalog_id name names description picks terms payment_terms valid_days questions position archived_at created_by_profile_id owner_plugin '
            . 'created_at updated_at deposit_bp cost_inputs',
        'referral_attributions' => 'id code_id referrer_contact_id friend_contact_id friend_profile_id source status awaiting_approval reject_reason qualifying_subject_type '
            . 'qualifying_subject_id qualifying_amount_minor currency cost_minor created_by_profile_id decided_by_profile_id joined_at qualified_at '
            . 'rewarded_at rejected_at reversed_at',
        'referral_codes' => 'id program_id contact_id profile_id code created_at expires_at revoked_at',
        'referral_events' => 'id kind code_id attribution_id reason created_by_profile_id created_at',
        'referral_settings' => 'id program_id enabled referrer_perk friend_perk min_amount_minor currency qualify_days monthly_cap code_valid_days point_value_minor '
            . 'approval updated_by_profile_id created_at updated_at',
        'relations' => 'id from_person_id to_person_id relationship_type_id created_at',
        'resource_role_assignments' => 'id resource_type resource_id role_id profile_id created_at',
        'role_permissions' => 'id role_id permission_id created_at granted_by_plugin',
        'roles' => 'id name created_at description parent_id plugin_key private_set_by',
        'route_certificates' => 'route_id told_at told_by place',
        'route_opinions' => 'id route_id step_id reviewer_profile_id requested_by message requested_at due_at reminded_at late_told_at answered_at subject_version '
            . 'closed_at closed_reason closed_by used_event_id overall',
        'route_signatures' => 'id document_id route_id event_id step_id subject_type subject_id subject_version content_hash signer_profile_id signer_name signer_email '
            . 'capacity on_behalf_of confirmed_by signed_at ip_address user_agent consent_version appearance appearance_hash record_hash seal seal_key_id '
            . 'kind stamp_id stamp_name stamp_legal_name',
        'route_step_values' => 'id route_id step_id event_id value_key value entered_by created_at',
        'route_subject_versions' => 'id subject_type subject_id version content_hash data created_by created_at',
        'sales_deliveries' => 'id order_id number location_id delivered_on batch_key note document_id created_by_profile_id agent_id on_behalf_of_profile_id created_at',
        'sales_delivery_lines' => 'id delivery_id order_line_id quantity base_quantity created_at',
        'sales_order_invoice_lines' => 'id order_id order_line_id invoice_id quantity created_at',
        'sales_order_lines' => 'id order_id position variant_id unit_id description quantity quantity_decimals base_quantity delivered_quantity invoiced_quantity '
            . 'needs_delivery price_minor discount_bp tax_category tax_bp line_total_minor quote_line_id created_at updated_at',
        'sales_orders' => 'id number status contact_id deal_id quote_id location_id order_date expected_on currency prices_include_tax subtotal_minor tax_minor '
            . 'total_minor customer_ref notes source_plugin created_by_profile_id agent_id on_behalf_of_profile_id cancelled_by_profile_id cancel_reason '
            . 'delivered_at invoiced_at cancelled_at created_at updated_at',
        'sales_quote_conversions' => 'id quote_id target target_id target_label converted_by_profile_id created_at',
        'sales_quote_lines' => 'id quote_id position variant_id unit_id description quantity quantity_decimals base_quantity price_minor discount_bp tax_category tax_bp '
            . 'line_total_minor created_at',
        'sales_quotes' => 'id number revision replaces_id status contact_id issue_date valid_until currency prices_include_tax subtotal_minor tax_minor total_minor '
            . 'notes terms route_id document_id source_plugin created_by_profile_id agent_id on_behalf_of_profile_id approved_by_profile_id decided_by_name '
            . 'decided_by_profile_id decided_online decline_reason submitted_at approved_at sent_at decided_at converted_at cancelled_at created_at '
            . 'updated_at deal_id proposal_id',
        'saved_block_uses' => 'id saved_block_id source_id version created_at',
        'saved_block_versions' => 'id saved_block_id version blocks created_at',
        'saved_blocks' => 'id name description mode sharing owner_profile_id blocks per_document_keys version archived_at created_at updated_at per_document_parts',
        'splash_roles' => 'splash_id role_id',
        'splashes' => 'id status kind audience reach place texts link picture starts_on ends_on published_at ended_at created_by_profile_id created_at updated_at notice_for reason',
        'state_changes' => 'id platform_id subject subject_id from_state to_state by_kind profile_id agent_id reason created_at',
        'stored_files' => 'id kind content_type byte_size checksum_sha256 filename created_by_profile_id created_at',
        'tag_groups' => 'id group_key display_name created_at updated_at',
        'tags' => 'id group_id name created_at updated_at',
        'tenant_code_plugins' => 'plugin_name enabled trial_started_at trial_ends_at access_lapsed_at changed_by_profile_id changed_at',
        'tenant_email_domains' => 'id domain default_role_id auto_provision created_at verified_at',
        'tenant_entitlements' => 'id entitlement_key value updated_by updated_at',
        'tenant_handle_history' => 'id handle changed_at changed_by_profile_id held_until source',
        'tenant_notification_settings' => 'id channel transport from_address from_name reply_to enabled created_at updated_at',
        'tenant_plan' => 'plan_id assigned_by assigned_at status current_period_end grace_until enforcement_mode billed_externally',
        'tenant_plan_addons' => 'plan_id quantity assigned_by assigned_at',
        'tenant_plugins' => 'id plugin_key active_version_id enabled updated_at automations_enabled',
        'tenant_settings' => 'id setting_key value updated_at',
        'theme_versions' => 'id theme_id version source document created_by_profile_id created_at',
        'themes' => 'id theme_id version source document signature_verified created_by_profile_id created_at updated_at',
        'time_codes' => 'id code name names kind billable proposal_item_id taskaat_task_ref contact_id position closed_at created_by_profile_id owner_plugin '
            . 'created_at updated_at',
        'time_entries' => 'id profile_id work_date minutes time_code_id billable note source running_since created_by_profile_id agent_id on_behalf_of_profile_id '
            . 'external_ref owner_plugin locked_at created_at updated_at',
        'time_window_state_events' => 'id time_window_id action actor_profile_id reason cascaded_from_window_id occurred_at',
        'time_window_types' => 'id type_key label parent_type_id source created_at updated_at',
        'time_windows' => 'id window_type_id parent_window_id window_key label starts_on ends_on state created_at updated_at',
        'translations' => 'id language_id domain key translation created_at updated_at source_managed',
        'two_factor_policies' => 'id scope_type scope_id grace_period_days created_by created_at updated_at',
        'user_groups' => 'id name description rule_kind rule_config created_by created_at updated_at',
        'webchat_visitors' => 'id conversation_id profile_id display_name email created_at last_seen_at contact_id',
        'webhook_subscriptions' => 'id profile_id name events full_record previous_until status paused_at pause_reason failures hold_until sending_since last_attempt_at '
            . 'last_success_at created_at updated_at',
        'workspace_owners' => 'id profile_id added_by_profile_id created_at',
        'workspace_ownership_offers' => 'id kind from_profile_id to_profile_id leave_after status expires_at decided_at decided_by_profile_id created_at',
        'workspace_signup_settings' => 'mode role_id allowed_domains updated_by updated_at customer_invites',
    ];

    /** @var array<string, array<string, string>> table => column => why it stays out */
    private const WITHHELD = [
        'acc_entries' => ['idempotency_key' => 'used once to stop the same thing happening twice'],
        'agent_actions' => ['arguments' => 'what an agent was about to do, in full; it may quote what the owner cannot read', 'inverse' => 'what an agent was about to do, in full; it may quote what the owner cannot read', 'undo_result' => 'what an agent was about to do, in full; it may quote what the owner cannot read'],
        'agent_proposals' => ['item_version' => 'a check value that means nothing outside the workspace', 'item_list' => 'what an agent was about to do, in full; it may quote what the owner cannot read', 'arguments' => 'what an agent was about to do, in full; it may quote what the owner cannot read', 'arguments_hash' => 'what an agent was about to do, in full; it may quote what the owner cannot read', 'diff' => 'what an agent was about to do, in full; it may quote what the owner cannot read', 'result' => 'what an agent was about to do, in full; it may quote what the owner cannot read'],
        'calendar_bookings' => ['manage_token_hash' => 'secret'],
        'calendar_staff' => ['feed_token_hash' => 'secret'],
        'calendar_waitlist_offers' => ['token_hash' => 'secret'],
        'chat_participants' => ['from_tenant_id' => "another workspace's id"],
        'connections' => ['oauth_started_at' => 'working state', 'oauth_state_hash' => 'secret', 'oauth_verifier_encrypted' => 'secret', 'preview' => 'may hold a secret', 'secret_encrypted' => 'secret', 'settings' => 'may hold a secret', 'token_expires_at' => 'working state'],
        'customer_signups' => ['token_hash' => 'secret'],
        'document_qr_tokens' => ['token' => 'secret'],
        'form_guided_runs' => ['visitor_hash' => 'secret'],
        'identity_providers' => ['client_secret_encrypted' => 'secret'],
        'inv_moves' => ['idempotency_key' => 'used once to stop the same thing happening twice'],
        'inv_operations' => ['idempotency_key' => 'used once to stop the same thing happening twice'],
        'inv_orders' => ['idempotency_key' => 'used once to stop the same thing happening twice'],
        'invitations' => ['token_hash' => 'secret'],
        'loy_entries' => ['funded_by_tenant_id' => "another workspace's id"],
        'pay_gateways' => ['webhook_key' => 'secret'],
        'pay_intents' => ['pay_url' => 'secret'],
        'pay_refunds' => ['request_key' => 'used once to stop the same thing happening twice'],
        'payment_transactions' => ['external_reference' => "the payment provider's reference", 'payment_method_id' => "the payment provider's reference", 'raw_payload' => "the payment provider's reference"],
        'platforms' => ['owner_tenant_id' => "this workspace's id"],
        'promo_redemptions' => ['guest_hash' => 'secret'],
        'prop_proposals' => ['idempotency_key' => 'used once to stop the same thing happening twice', 'public_token_hash' => 'secret', 'scope_token_hash' => 'secret'],
        'prop_setup_links' => ['token_hash' => 'secret'],
        'referral_attributions' => ['funded_by_tenant_id' => "another workspace's id"],
        'sales_deliveries' => ['idempotency_key' => 'used once to stop the same thing happening twice'],
        'sales_orders' => ['idempotency_key' => 'used once to stop the same thing happening twice'],
        'sales_quotes' => ['idempotency_key' => 'used once to stop the same thing happening twice', 'public_token_hash' => 'secret'],
        'stored_files' => ['storage_key' => 'where Whity keeps the file; the file itself is in the export'],
        'tenant_email_domains' => ['verification_token' => 'secret'],
        'tenant_notification_settings' => ['config' => 'may hold a secret', 'credentials_encrypted' => 'secret'],
        'tenant_plan' => ['external_ref' => "the payment provider's reference"],
        'webchat_visitors' => ['ip_hash' => 'about the device of a visitor', 'token_hash' => 'secret'],
        'webhook_subscriptions' => ['previous_secret_encrypted' => 'secret', 'secret_encrypted' => 'secret', 'url' => 'may hold a secret'],
    ];

    /** @return list<string> The tables an export holds. */
    public static function tables(): array
    {
        return array_keys(self::COLUMNS);
    }

    /** @return list<string> Empty for a table that isn't exported. */
    public static function of(string $table): array
    {
        return isset(self::COLUMNS[$table]) ? explode(' ', self::COLUMNS[$table]) : [];
    }

    /** @return array<string, string> column => why it stays out */
    public static function withheld(string $table): array
    {
        return self::WITHHELD[$table] ?? [];
    }

    /** @return list<string> */
    public static function tablesWithWithheldColumns(): array
    {
        return array_keys(self::WITHHELD);
    }
}
