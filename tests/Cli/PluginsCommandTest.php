<?php

namespace Whity\Tests\Cli;

use PHPUnit\Framework\TestCase;
use Whity\Cli\Commands\PluginsCommand;
use Whity\Core\Response;

/**
 * Tests for PluginsCommand
 */
class PluginsCommandTest extends TestCase
{
    /**
     * Test plugin list command
     */
    public function testPluginList(): void
    {
        $command = $this->getMockBuilder(PluginsCommand::class)
            ->onlyMethods(['callApi'])
            ->getMock();

        $mockResponse = new Response(200, json_encode([
            'data' => [
                [
                    'id' => 'AdminStats',
                    'name' => 'AdminStats',
                    'enabled' => true,
                    'route' => '/api/admin/stats',
                    'method' => 'GET'
                ]
            ]
        ]));

        $command->expects($this->once())
            ->method('callApi')
            ->with('GET', '/api/plugins')
            ->willReturn($mockResponse);

        ob_start();
        $exitCode = $command->execute(['list']);
        $output = ob_get_clean();

        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('AdminStats', $output);
        $this->assertStringContainsString('Enabled', $output);
    }

    /**
     * Test plugin enable command
     */
    public function testPluginEnable(): void
    {
        $command = $this->getMockBuilder(PluginsCommand::class)
            ->onlyMethods(['callApi'])
            ->getMock();

        $mockResponse = new Response(200, json_encode([
            'data' => ['message' => 'Plugin AdminStats enabled']
        ]));

        $command->expects($this->once())
            ->method('callApi')
            ->with('POST', '/api/plugins/AdminStats/enable')
            ->willReturn($mockResponse);

        ob_start();
        $exitCode = $command->execute(['enable', 'AdminStats']);
        $output = ob_get_clean();

        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('enabled successfully', $output);
    }

    public function testUninstallCommandDryRunPrintsPlan(): void
    {
        $command = $this->getMockBuilder(PluginsCommand::class)
            ->onlyMethods(['callApi'])
            ->getMock();

        $mockResponse = new Response(200, json_encode([
            'data' => [
                'plugin' => 'HelloWorld',
                'status' => 'active',
                'migrations_to_roll_back' => ['plugin:HelloWorld:CreateHelloTable'],
                'directory' => '/app/plugins/HelloWorld',
                'will_remove_directory' => true,
            ]
        ]));

        $command->expects($this->once())
            ->method('callApi')
            ->with('POST', '/api/plugins/HelloWorld/uninstall', ['dry_run' => true, 'force' => false, 'now' => false])
            ->willReturn($mockResponse);

        ob_start();
        $exitCode = $command->execute(['uninstall', 'HelloWorld', '--dry-run']);
        $output = ob_get_clean();

        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('HelloWorld', $output);
        $this->assertStringContainsString('dry-run', strtolower($output));
    }

    public function testUninstallCommandExecutesAndReportsResult(): void
    {
        $command = $this->getMockBuilder(PluginsCommand::class)
            ->onlyMethods(['callApi'])
            ->getMock();

        $mockResponse = new Response(200, json_encode([
            'data' => [
                'plugin' => 'HelloWorld',
                'disabled' => true,
                'migrations_rolled_back' => [],
                'directory_removed' => true,
                'errors' => [],
            ]
        ]));

        $command->expects($this->once())
            ->method('callApi')
            ->with('POST', '/api/plugins/HelloWorld/uninstall', ['dry_run' => false, 'force' => false, 'now' => false])
            ->willReturn($mockResponse);

        ob_start();
        $exitCode = $command->execute(['uninstall', 'HelloWorld']);
        $output = ob_get_clean();

        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('uninstalled', strtolower($output));
    }

    /** WHIT-2108: --now says what goes, and nothing goes until the name is typed. */
    #[\PHPUnit\Framework\Attributes\DataProvider('answers')]
    public function testRemovingAtOnceAsksForTheName(?string $answer, ?string $flag, int $exit, int $calls, string $says): void
    {
        $command = $this->getMockBuilder(PluginsCommand::class)->onlyMethods(['callApi', 'answer'])->getMock();
        $command->method('answer')->willReturn($answer);
        $sent = [];
        $command->method('callApi')->willReturnCallback(static function (string $method, string $path, ?array $body) use (&$sent): Response {
            $sent[] = $body;

            return ($body['confirm'] ?? null) === 'HelloWorld'
                ? Response::json(['data' => ['plugin' => 'HelloWorld', 'errors' => [], 'files' => 12, 'secrets' => 1, 'left' => ['7' => ['files' => 3, 'secrets' => 0]]]])
                : Response::error('Say its name.', 422, ['reason' => 'confirm_name', 'plugin' => 'HelloWorld', 'deletes' => ['tables' => ['hello_notes'], 'tables_stay' => false, 'files' => 12, 'secrets' => 1, 'left' => ['7' => ['files' => 3, 'secrets' => 0]], 'workspaces' => 4]]);
        });

        ob_start();
        $code = $command->execute($flag === '' ? ['uninstall', 'HelloWorld', '--now'] : ['uninstall', 'HelloWorld', '--now', $flag]);
        $output = (string) ob_get_clean();

        $this->assertSame([$exit, $calls], [$code, count($sent)]);
        $this->assertStringContainsString($says, $output);
        $this->assertStringContainsString('workspace 7', $output);
    }

    /** @return iterable<string, array{?string, ?string, int, int, string}> */
    public static function answers(): iterable
    {
        yield 'says how many use it' => [null, null, 1, 1, '4 workspaces use it. Their admins get a notice in their Inbox.'];
        yield 'says about' => [null, null, 1, 1, 'about 12'];
        yield 'typed right' => ['HelloWorld', null, 0, 2, 'its data is deleted'];
        yield 'typed wrong' => ['helloworld', null, 1, 1, 'Nothing was removed'];
        yield 'nobody there' => [null, null, 1, 1, '--confirm=HelloWorld'];
        yield 'a script' => [null, '--confirm=HelloWorld', 0, 1, 'its data is deleted'];
        yield 'a script with the wrong name' => [null, '--confirm=Other', 1, 1, 'hello_notes'];
    }

    public function testUninstallCommandReturnsNonZeroOnError(): void
    {
        $command = $this->getMockBuilder(PluginsCommand::class)
            ->onlyMethods(['callApi'])
            ->getMock();

        $mockResponse = new Response(409, json_encode([
            'data' => [
                'plugin' => 'BadPlugin',
                'disabled' => true,
                'migrations_rolled_back' => [],
                'directory_removed' => false,
                'errors' => ['Failed to remove tracking row'],
            ]
        ]));

        $command->expects($this->once())
            ->method('callApi')
            ->with('POST', '/api/plugins/BadPlugin/uninstall', ['dry_run' => false, 'force' => false, 'now' => false])
            ->willReturn($mockResponse);

        ob_start();
        $exitCode = $command->execute(['uninstall', 'BadPlugin']);
        $output = ob_get_clean();

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('error', strtolower($output));
    }

    /** #1907: approving an existing role for a plugin goes through the app's API. */
    public function testRoleApproveCallsTheApproveRoute(): void
    {
        $command = $this->getMockBuilder(PluginsCommand::class)
            ->onlyMethods(['callApi'])
            ->getMock();

        $command->expects($this->once())
            ->method('callApi')
            ->with('POST', '/api/plugins/HelloWorld/roles/hello_viewer/approve', ['tenant_id' => 3])
            ->willReturn(new Response(200, (string) json_encode(['data' => ['already_allowed' => false]])));

        ob_start();
        $exitCode = $command->execute(['role-approve', 'HelloWorld', 'hello_viewer', '--tenant', '3']);
        $output = (string) ob_get_clean();

        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('Approved: HelloWorld', $output);
    }

    public function testRoleApproveWithoutATenantApprovesTheGlobalRole(): void
    {
        $command = $this->getMockBuilder(PluginsCommand::class)
            ->onlyMethods(['callApi'])
            ->getMock();

        $command->expects($this->once())
            ->method('callApi')
            ->with('POST', '/api/plugins/HelloWorld/roles/hello_viewer/approve', [])
            ->willReturn(new Response(403, '{"error":"Plugins are installed and changed by the platform operator."}'));

        ob_start();
        $exitCode = $command->execute(['role-approve', 'HelloWorld', 'hello_viewer']);
        $output = (string) ob_get_clean();

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('platform operator', $output);
    }

    public function testRoleApproveNeedsAPluginAndARole(): void
    {
        $command = $this->getMockBuilder(PluginsCommand::class)
            ->onlyMethods(['callApi'])
            ->getMock();
        $command->expects($this->never())->method('callApi');

        ob_start();
        $missing = $command->execute(['role-approve', 'HelloWorld']);
        $badTenant = $command->execute(['role-approve', 'HelloWorld', 'hello_viewer', '--tenant', 'x']);
        $output = (string) ob_get_clean();

        $this->assertSame(1, $missing);
        $this->assertSame(1, $badTenant);
        $this->assertStringContainsString('Usage: whity-cli plugin role-approve', $output);
    }
}
