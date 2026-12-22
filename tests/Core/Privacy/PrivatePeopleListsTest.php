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
    /** Names one person on a record that is already open: next, "a private person" instead of the name. */
    private const NAMES_ON_A_RECORD = [
        'Api/RoutesApiHandler.php',
        'Core/Accounting/Expenses.php',
        'Core/Audit/AuditPresenter.php',
        'Core/Calendar/CalendarRepository.php',
        'Core/Catalogue/IssuedCoupons.php',
        'Core/Crm/Activities.php',
        'Core/Crm/Leads.php',
        'Core/Crm/PipelineReports.php',
        'Core/Delegation/AwayService.php',
        'Core/Delegation/DelegationRepository.php',
        'Core/Document/DocumentPeople.php',
        'Core/Document/Routing/DocumentRouter.php',
        'Core/Document/Routing/RouteRecipientRepository.php',
        'Core/Document/Signing/CompanyStampRepository.php',
        'Core/Document/Signing/SigningService.php',
        'Core/Form/FormSubmissionRouteSubject.php',
        'Core/Form/SubmissionProgress.php',
        'Core/Messaging/MessagingService.php',
        'Core/Plugin/Tenant/TenantRecordRepository.php',
        'Core/Taskaat/TaskPeople.php',
        'Core/TimeLog/TimeLog.php',
    ];

    /** Reads the caller's own memberships or details, or looks one address up. */
    private const ABOUT_THE_CALLER = [
        'Api/CustomerAreaApiHandler.php',
        'Api/MeHomeApiHandler.php',
        'Api/MeWorkspacesApiHandler.php',
        'Auth/AuthHandler.php',
        'Core/Contacts/ContactRepository.php',
        'Core/Form/PrefillResolver.php',
        'Core/Identity/OperatorSignIn.php',
        'Core/Loyalty/LoyaltyAccounts.php',
        'Core/Messaging/ConversationRepository.php',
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

    /** Not reached by a connected AI app: the data feed has its own keys, the seeder is a command. */
    private const NOT_FOR_AI_APPS = [
        'Core/Report/Feed/Datasets/StaffDataset.php',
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
        $decided = [...self::NAMES_ON_A_RECORD, ...self::ABOUT_THE_CALLER, ...self::NEVER_PRIVATE, ...self::NOT_FOR_AI_APPS];
        sort($decided);

        self::assertSame(
            $decided,
            $undecided,
            'A file reads people together with their memberships. If it lists people, add PrivatePeople::leaveOut() and a case to '
            . 'PrivatePeopleRealEngineTest; if not, write it down here with the reason. A file that is gone, or asks now, leaves the list.'
        );
    }
}
