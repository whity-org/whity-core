'use client';

import { useCallback, useLayoutEffect, useRef } from 'react';
import { useLanguageCode, useTranslation, type TranslateFn } from '@whity/features/i18n';
import { refusedText } from '@/lib/refused-text';
import { ChatError } from './chat-api';

/** What each refusal says, by the code the server gives it. */
function refusals(t: TranslateFn, details: Readonly<Record<string, unknown>>): Record<string, string> {
  const value = (key: string): string => String(details[key] ?? '');

  return {
    chat_gone: t('refused.chatGone', 'You can’t open this chat any more.'),
    staff_only: t('refused.staffOnly', 'Team chat is for the people who work here.'),
    needs_reply: t('refused.needsReply', 'You need the permission to reply to customers.'),
    needs_messages: t('refused.needsMessages', 'You need the permission to manage customer messages.'),
    people_only: t('refused.peopleOnly', 'Only a person can do this.'),
    message_empty: t('refused.messageEmpty', 'Write something first.'),
    message_emptied: t('refused.messageEmptied', 'The message is empty. To take it back, delete it instead.'),
    message_too_long: t('refused.messageTooLong', 'This is too long. Use at most {max} characters.', { max: value('max') }),
    message_gone: t('refused.messageGone', 'This message isn’t here any more.'),
    message_deleted: t('refused.messageDeleted', 'This message was deleted.'),
    reply_gone: t('refused.replyGone', 'The message you are answering isn’t in this chat any more.'),
    not_your_message: t('refused.notYourMessage', 'You can only change your own messages.'),
    nothing_to_edit: t('refused.nothingToEdit', 'There are no words here to edit.'),
    delete_too_late: t('refused.deleteTooLate', 'A message can be deleted for everyone up to 2 days after it was sent.'),
    no_forward: t('refused.noForward', 'This message can’t be forwarded.'),
    pick_emoji: t('refused.pickEmoji', 'Pick an emoji to react with.'),
    thread_unread: t('refused.threadUnread', 'A reply in a thread can’t be marked unread.'),
    file_empty: t('refused.fileEmpty', 'That file is empty.'),
    file_too_large: t('refused.fileTooLarge', 'That file is too large. Files can be up to {max} MB.', { max: value('max') }),
    chat_file_kind: t('refused.chatFileKind', 'Chat takes photos, videos, voice messages, PDF, Word, Excel, PowerPoint, text, CSV and zip files.'),
    file_not_stored: t('refused.fileNotStored', 'The file could not be kept. Try again.'),
    file_not_yours: t('refused.fileNotYours', 'A file on this message is not one you uploaded here. Add it again.'),
    too_many_on_message: t('refused.tooManyOnMessage', 'A message can have at most {max} files.', { max: value('max') }),
    file_gone: t('refused.fileGone', 'This file isn’t here any more.'),
    no_files_here: t('refused.noFilesHere', 'Files aren’t available in this chat.'),
    voice_long: t('refused.voiceLong', 'A voice message can be up to 5 minutes long.'),
    poll_question: t('refused.pollQuestion', 'Write the poll’s question.'),
    poll_answers: t('refused.pollAnswers', 'A poll has from 2 to {max} different answers.', { max: value('max') }),
    not_a_poll: t('refused.notAPoll', 'This message is not a poll.'),
    poll_closed: t('refused.pollClosed', 'This poll has closed.'),
    poll_one: t('refused.pollOne', 'This poll takes one answer.'),
    record_gone: t('refused.recordGone', 'This record isn’t in the workspace any more. Choose another one.'),
    bot_gone: t('refused.botGone', 'This bot isn’t here any more.'),
    choose_one: t('refused.chooseOne', 'Choose from the list.'),
    admins_make_channels: t('refused.adminsMakeChannels', 'Only admins make channels in this workspace.'),
    admins_only: t('refused.adminsOnly', 'Only admins can do that.'),
    maker_or_admins: t('refused.makerOrAdmins', 'Only the person who made this channel and the admins can do that.'),
    starter_only: t('refused.starterOnly', 'Only the person who started this chat can remove people.'),
    keepers_only: t('refused.keepersOnly', 'Only the people who look after this channel can do that.'),
    keepers_write: t('refused.keepersWrite', 'Only the people who look after this channel write here. You can reply in a thread.'),
    channel_archived: t('refused.channelArchived', 'This channel is archived. Bring it back first.'),
    stays_private: t('refused.staysPrivate', 'A private channel can’t be made public. People wrote in it thinking it was private.'),
    stays_public: t('refused.staysPublic', 'Everyone who works here is in this channel, so it stays public.'),
    join_before_private: t('refused.joinBeforePrivate', 'Join this channel first. Once it is private, only the people in it see it.'),
    join_first: t('refused.joinFirst', 'Join this channel first.'),
    everyone_public: t('refused.everyonePublic', 'Only a public channel can be one that everyone joins.'),
    mute_instead: t('refused.muteInstead', 'Everyone who works here is in this channel. You can mute it instead.'),
    channel_name: t('refused.channelName', 'Give the channel a name.'),
    channel_name_letters: t('refused.channelNameLetters', 'A channel name has letters, numbers, - and _ only.'),
    channel_name_taken: t('refused.channelNameTaken', 'There is already a channel with that name.'),
    name_too_long: t('refused.nameTooLong', 'The name is too long. Use at most {max} characters.', { max: value('max') }),
    topic_too_long: t('refused.topicTooLong', 'The topic is too long. Use at most {max} characters.', { max: value('max') }),
    group_name: t('refused.groupName', 'Give the group a name.'),
    group_name_only: t('refused.groupNameOnly', 'Only a group chat has a name.'),
    someone_else: t('refused.someoneElse', 'Choose someone other than yourself.'),
    person_gone: t('refused.personGone', 'This person isn’t in the workspace any more. Choose someone else.'),
    already_here: t('refused.alreadyHere', 'They are already in this chat.'),
    not_in_chat: t('refused.notInChat', 'They are not in this chat any more.'),
    not_in_team_chat: t('refused.notInTeamChat', 'They are not in team chat, so they would not see this.'),
    conversation_closed: t('refused.conversationClosed', 'This conversation is closed.'),
    agent_gone: t('refused.agentGone', 'This agent isn’t available any more. Choose another one.'),
    agents_added: t('refused.agentsAdded', 'A person has to add the agent to the channel.'),
    agent_adder: t('refused.agentAdder', 'Only the person an agent works for can add it to a chat.'),
    agent_reads: t('refused.agentReads', 'Choose what the agent can read: from now on, the last 7 days or everything.'),
    agent_already_here: t('refused.agentAlreadyHere', '{agent} is already in this chat.', { agent: value('agent') }),
    agent_person_first: t('refused.agentPersonFirst', 'An agent works for someone in the chat. Add that person first.'),
    agent_not_yours: t('refused.agentNotYours', '{agent} doesn’t work for you yet. Set it up in Agents first.', { agent: value('agent') }),
    agent_not_theirs: t('refused.agentNotTheirs', '{agent} doesn’t work for {name} yet. {name} can set it up in Agents.', { agent: value('agent'), name: value('name') }),
    agent_owner_decides: t('refused.agentOwnerDecides', 'Only the person the agent works for can decide this.'),
    not_waiting: t('refused.notWaiting', 'This was already decided. Load the page again.'),
    proposal_gone: t('refused.proposalGone', 'This proposal isn’t here any more.'),
    news_not_yours: t('refused.newsNotYours', 'You can only choose news about things you can see yourself.'),
    later_full: t('refused.laterFull', 'You already keep {max} messages for later. Mark some as done first.', { max: value('max') }),
    later_time: t('refused.laterTime', 'Choose a later time, within a year.'),
    reminder_empty: t('refused.reminderEmpty', 'Write what to be reminded of.'),
    reminder_long: t('refused.reminderLong', 'The reminder is too long. Use at most {max} characters.', { max: value('max') }),
    reminders_full: t('refused.remindersFull', 'You already have {max} reminders. Mark some as done first.', { max: value('max') }),
    reminder_gone: t('refused.reminderGone', 'This reminder isn’t here any more.'),
    scheduled_full: t('refused.scheduledFull', 'You already have {max} messages waiting to be sent.', { max: value('max') }),
    already_sent: t('refused.alreadySent', 'This message was already sent or deleted.'),
    status_emoji: t('refused.statusEmoji', 'Pick an emoji for your status.'),
    status_empty: t('refused.statusEmpty', 'Pick an emoji or write a few words.'),
    keyword_long: t('refused.keywordLong', 'A word or phrase is too long. Use at most {max} characters for each.', { max: value('max') }),
    keywords_full: t('refused.keywordsFull', 'You can have at most {max} words or phrases.', { max: value('max') }),
    date_wrong: t('refused.dateWrong', 'Write the date as year, month and day, like 2026-12-31.'),
    programs_full: t('refused.programsFull', 'A channel can have at most {max} of these. Delete one you no longer use.', { max: value('max') }),
    program_name: t('refused.programName', 'Give it a name, such as the program that will post.'),
    already_deleted: t('refused.alreadyDeleted', 'It was already deleted.'),
    booking_off: t('refused.bookingOff', 'Turn on the booking page in Calendar settings to send booking times.'),
    choose_service: t('refused.chooseService', 'Choose a service the booking page offers.'),
    choose_times: t('refused.chooseTimes', 'Add at least one time from now on.'),
    choose_form: t('refused.chooseForm', 'Choose a form that has a public link.'),
    payment_link: t('refused.paymentLink', 'The payment link has to be a secure one from Whity Pay.'),
    payment_words: t('refused.paymentWords', 'Say what the payment is for, with its amount and currency.'),
    email_wrong: t('refused.emailWrong', 'That email address doesn’t look right.'),
    no_email: t('refused.noEmail', 'This person has no email address.'),
    no_address_there: t('refused.noAddressThere', 'This customer hasn’t written on that channel, so there is no address to send to.'),
    from_website: t('refused.fromWebsite', 'This person wrote from the website form, so an answer here can’t reach them. Write to the address they gave, shown with the request.'),
    template_only: t('refused.templateOnly', 'The customer hasn’t written recently, so this channel only takes an approved template now.'),
    channel_off: t('refused.channelOff', 'This way of sending is turned off here. Choose another one.'),
  };
}

/**
 * Why Chat could not do something, in the reader’s language (#3480), or `generic`
 * when nobody said. The function never changes, so an effect that uses it runs
 * once and not again when the words arrive.
 */
export function useChatErrorText(): (e: unknown, generic: string) => string {
  const t = useTranslation('chat');
  const language = useLanguageCode();
  const now = useRef({ t, language });
  useLayoutEffect(() => {
    now.current = { t, language };
  });

  return useCallback((e, generic) => {
    const { t, language } = now.current;
    if (!(e instanceof ChatError)) return language === 'en' && e instanceof Error && e.message !== '' ? e.message : generic;

    return refusedText({ error: e.message, details: e.why }, language, refusals(t, e.why), generic);
  }, []);
}
