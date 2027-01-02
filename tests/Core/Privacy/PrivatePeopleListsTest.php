<?php

declare(strict_types=1);

namespace Tests\Core\Privacy;

use PHPUnit\Framework\TestCase;

/**
 * Keeps the set of core's lists of people complete (WHIT-1735).
 *
 * A file that reads people's names together with their memberships is, or may
 * become, a list of a workspace's people. It either asks
 * {@see \Whity\Core\Privacy\PrivatePeople}, or it is written down here with the
 * reason it does not. A new file fails until somebody decides.
 */
final class PrivatePeopleListsTest extends TestCase
{
    /** Names the member of staff who did the work or whom it belongs to; the work needs a permission. */
    private const STAFF_AT_WORK = [
        'Core/Calendar/CalendarRepository.php',
        'Core/Crm/Activities.php',
        'Core/Crm/Leads.php',
        'Core/Crm/PipelineReports.php',
    ];

    /** The name is stored, printed on a document or sent to another service, where it stays the person's own. */
    private const KEPT_AS_IT_IS = [
        'Core/Accounting/Expenses.php',
        'Core/Form/FormSubmissionRouteSubject.php',
        // Who applied, in the notice to whoever the application waits for, who opens it and reads the name there.
        'Core/Form/SubmissionNames.php',
        'Core/Messaging/MessagingService.php',
        'Core/Plugin/Tenant/TenantRecordRepository.php',
        'Core/Taskaat/TaskPeople.php',
    ];

    /** Reads the caller's own memberships or details, or looks one address up. */
    private const ABOUT_THE_CALLER = [
        'Api/CustomerAreaApiHandler.php',
        'Api/MeHomeApiHandler.php',
        'Api/MeWorkspacesApiHandler.php',
        'Auth/AuthHandler.php',
        // Reads the manager who asked, to put their own name in the invitation.
        'Core/Chat/Invites/ChatListInviteSending.php',
        // Reads the two people of a chat one to one. Only the staff member's name goes into a notification, never the private person's.
        'Core/Chat/PrivateChats/PrivateChatNotices.php',
        'Core/Contacts/ContactRepository.php',
        // Reads one person at a time, to write to them by their own name.
        'Core/Form/FormDraftReminders.php',
        'Core/Form/PrefillResolver.php',
        'Core/Identity/OperatorSignIn.php',
        'Core/Loyalty/LoyaltyAccounts.php',
        'Core/Signup/CustomerSignupService.php',
        'Core/Tenant/FederatedWorkspaceProvisioner.php',
        'Core/Tenant/LeavingNotifier.php',
    ];

    /** Names people who are not private by what they are: owners, founders, service accounts, new sign-ups. */
    private const NEVER_PRIVATE = [
        'Api/RegistrationsApiHandler.php',
        'Api/WorkspaceSignupApiHandler.php',
        'Core/ApiKeys/ServiceAccounts.php',
        'Core/Tenant/WorkspaceOwners.php',
    ];

    /** Not reached by a connected AI app: the sign-in provider's list of who can use the installation has its own signed token and its own choice by the operator, the data feed has its own keys, an owner's copy of the workspace has no permission slug, the emails about its deletion go to its own people, the seeder is a command, and only a signed-in person puts somebody in a role that reads visit records (staff, never a private person). */
    private const NOT_FOR_AI_APPS = [
        'Api/GivenPermissionsApiHandler.php',
        'Core/Identity/AiAppMatch.php',
        'Core/Report/Feed/Datasets/StaffDataset.php',
        'Core/Tenant/Deletion/DeletionNotifier.php',
        'Core/Tenant/Export/WorkspaceExporter.php',
        'Database/ScaleSeeder/ScaleSeeder.php',
    ];

    public function testEveryListOfPeopleIsDecidedOn(): void
    {
        $src = dirname(__DIR__, 3) . '/src/';
        $undecided = [];
        /** @var \SplFileInfo $file */
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($src, \FilesystemIterator::SKIP_DOTS)) as $file) {
            $code = $file->getExtension() === 'php' ? (string) file_get_contents($file->getPathname()) : '';
            if (
                preg_match('/(FROM|JOIN)\s+profiles\b/', $code) === 1
                && preg_match('/(FROM|JOIN)\s+memberships\b/', $code) === 1
                && str_contains($code, 'display_name')
                // includes() asks about the caller, so it says nothing about the people a file lists.
                && preg_match('/PrivatePeople::(?!includes)|ChatAudience::/', $code) !== 1
            ) {
                $undecided[] = str_replace('\\', '/', substr($file->getPathname(), strlen($src)));
            }
        }
        sort($undecided);
        $decided = [...self::STAFF_AT_WORK, ...self::KEPT_AS_IT_IS, ...self::ABOUT_THE_CALLER, ...self::NEVER_PRIVATE, ...self::NOT_FOR_AI_APPS];
        sort($decided);

        self::assertSame(
            $decided,
            $undecided,
            'A file reads people together with their memberships. If it lists people, add PrivatePeople::leaveOut() and a case to '
            . 'PrivatePeopleRealEngineTest; if it names them on a record, PrivatePeople::names() or onRecords(); if neither, write it down here with the reason. A file that is gone, or asks now, leaves the list.'
        );
    }
}
