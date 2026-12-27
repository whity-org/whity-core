<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Messaging;

use PHPUnit\Framework\TestCase;
use Whity\Core\Mail\MailException;
use Whity\Core\Mail\OutgoingEmail;
use Whity\Core\Messaging\Email\EmailChannel;
use Whity\Core\Messaging\Email\InboundEmailParser;
use Whity\Core\Messaging\Email\ReturnedEmail;

/** Reading customers' email, and the headers ours carry (ADR 0016 §4). */
final class InboundEmailParserTest extends TestCase
{
    public function testAMultipartReplyIsReadWithItsThreadingIds(): void
    {
        $raw = implode("\r\n", [
            'From: =?UTF-8?B?2LPYp9ix2Kk=?= <Sara@Example.TEST>',
            'To: hello@bakery.example',
            'Subject: Re: =?UTF-8?Q?Cake_order?=',
            'Message-ID: <reply-1@mail.example.test>',
            'In-Reply-To: <m.7.abc@whity.test>',
            'References: <m.5.aaa@whity.test>',
            '  <m.7.abc@whity.test>',
            'Content-Type: multipart/mixed; boundary="outer"',
            '',
            '--outer',
            'Content-Type: multipart/alternative; boundary="inner"',
            '',
            '--inner',
            'Content-Type: text/plain; charset=UTF-8',
            'Content-Transfer-Encoding: quoted-printable',
            '',
            'Yes please, two cakes =E2=80=94 thank you.',
            '--inner',
            'Content-Type: text/html; charset=UTF-8',
            '',
            '<p>Yes please</p>',
            '--inner--',
            '--outer',
            'Content-Type: application/pdf',
            'Content-Disposition: attachment; filename="x.pdf"',
            'Content-Transfer-Encoding: base64',
            '',
            'JVBERi0=',
            '--outer--',
        ]);

        $m = InboundEmailParser::parse($raw);

        self::assertNotNull($m);
        self::assertSame('sara@example.test', $m->from);
        self::assertSame('سارة', $m->fromName);
        self::assertSame('Re: Cake order', $m->subject);
        self::assertSame('Yes please, two cakes — thank you.', $m->body);
        self::assertSame('<p>Yes please</p>', $m->htmlBody);
        self::assertSame('<reply-1@mail.example.test>', $m->externalId);
        self::assertSame('<m.7.abc@whity.test>', $m->inReplyTo);
        self::assertSame(['<m.5.aaa@whity.test>', '<m.7.abc@whity.test>'], $m->references);
        self::assertSame(1, $m->attachmentsNotShown);
    }

    public function testAnHtmlOnlyBase64MailBecomesText(): void
    {
        $raw = "From: a@example.test\nSubject: Hi\nContent-Type: text/html; charset=ISO-8859-1\n"
            . "Content-Transfer-Encoding: base64\n\n" . base64_encode(mb_convert_encoding('<b>Caf&eacute;</b><script>x()</script><br>Bye', 'ISO-8859-1', 'UTF-8'));

        $m = InboundEmailParser::parse($raw);

        self::assertNotNull($m);
        self::assertSame("Café\nBye", $m->body);
    }

    public function testMailWithoutASenderIsRefused(): void
    {
        self::assertNull(InboundEmailParser::parse("Subject: no sender\n\nhello"));
        self::assertNull(InboundEmailParser::parse(''));
    }

    public function testReplyPrefixesAreStripped(): void
    {
        self::assertSame('Cake order', InboundEmailParser::baseSubject('Re: RE: Fwd: Cake order'));
        self::assertSame('طلب كعكة', InboundEmailParser::baseSubject('رد: طلب كعكة'));
        self::assertSame('Cake order', InboundEmailParser::baseSubject('Cake order'));
    }

    public function testSignatureIsCheckedInConstantTimeOverTheExactBody(): void
    {
        $sig = EmailChannel::sign('body', 'secret');
        self::assertTrue(EmailChannel::signatureMatches('body', $sig, 'secret'));
        self::assertFalse(EmailChannel::signatureMatches('body ', $sig, 'secret'));
        self::assertFalse(EmailChannel::signatureMatches('body', $sig, 'other'));
        self::assertFalse(EmailChannel::signatureMatches('body', '', 'secret'));
    }

    public function testOutgoingHeadersRefuseInjection(): void
    {
        $email = new OutgoingEmail('a@example.test', 'S', 'B', null, 'Bakery', '<m.1.x@h.test>', '<r@h.test>', ['<a@h.test>'], 'in@bakery.example');
        self::assertSame([
            'Message-ID: <m.1.x@h.test>',
            'In-Reply-To: <r@h.test>',
            'References: <a@h.test>',
            'Reply-To: in@bakery.example',
        ], $email->extraHeaders());

        $this->expectException(MailException::class);
        new OutgoingEmail('a@example.test', 'S', 'B', null, null, null, "<r@h.test>\r\nBcc: x@evil.test");
    }

    /** @return iterable<string, array{string, ?string, bool, string}> raw, Message-ID, final, status */
    public static function reports(): iterable
    {
        $mail = static fn (string $type, string $fields, string $last, string $more = ''): string => "From: postmaster@mx.example.test\n{$more}Content-Type: {$type}; boundary=b\n\n--b\nContent-Type: text/plain\n\nSorry.\n--b\nContent-Type: message/delivery-status\n\nReporting-MTA: dns; mx\n\n{$fields}\n\n{$last}--b--\n";
        $report = 'multipart/report; report-type="delivery-status"';
        $original = "--b\nContent-Type: text/rfc822-headers\n\nSubject: Hi\nMessage-ID:\n <m.1.aa@h>\n\n";

        yield 'only the headers came back' => [$mail($report, "Final-Recipient: rfc822; a@b.test\nAction: Failed (user unknown)\nStatus: 5.1.1 (bad mailbox)", $original), '<m.1.aa@h>', true, '5.1.1'];
        yield 'capital letters and Windows line ends' => [str_replace("\n", "\r\n", $mail('Multipart/Report; Report-Type=Delivery-Status', "ACTION: FAILED\nSTATUS: 5.0.0", $original)), '<m.1.aa@h>', true, '5.0.0'];
        yield 'still trying' => [$mail($report, "Action: delayed\nStatus: 4.4.7", $original), '<m.1.aa@h>', false, ''];
        yield 'arrived' => [$mail($report, "Action: delivered\nStatus: 2.0.0", $original), '<m.1.aa@h>', false, ''];
        yield 'the original is left out' => [$mail($report, "Action: failed\nStatus: 5.7.1", '', "In-Reply-To: <m.2.bb@h>\n"), '<m.2.bb@h>', true, '5.7.1'];
        yield 'nothing says which email' => [$mail($report, "Action: failed\nStatus: 5.1.1", ''), null, false, ''];
        yield 'a report that somebody read it' => [$mail('multipart/report; report-type=disposition-notification', "Action: failed", $original), null, false, ''];
        yield 'a person forwards a report' => [$mail('multipart/mixed', "Action: failed\nStatus: 5.1.1", $original), null, false, ''];
        yield 'an ordinary email' => ["From: a@b.test\nSubject: Undelivered Mail Returned to Sender\n\nAction: failed", null, false, ''];
        yield 'nothing' => ['', null, false, ''];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('reports')]
    public function testAReportSaysWhichEmailCameBackAndWhetherItIsFinal(string $raw, ?string $messageId, bool $final, string $status): void
    {
        $found = InboundEmailParser::returned($raw);
        self::assertSame($messageId, $found?->messageId);
        if ($found !== null) {
            self::assertSame([$final, $status], [$found->final, $found->status]);
        }
    }

    public function testTheReasonIsOursInPlainWords(): void
    {
        $why = static fn (string $status): string => (new ReturnedEmail('<a@b>', true, $status))->reason();
        self::assertSame(
            ['returned.no_address', 'returned.mailbox_full', 'returned.mailbox_closed', 'returned.too_large', 'returned.not_delivered'],
            [$why('5.1.1'), $why('4.2.2'), $why('5.2.1'), $why('5.3.4'), $why('')]
        );
        $arabic = json_decode((string) file_get_contents(__DIR__ . '/../../../../database/i18n/ar/admin.json'), true);
        $texts = [];
        array_walk_recursive($arabic, static function (mixed $text, int|string $key) use (&$texts): void {
            $texts[$key] = $text;
        });
        foreach (array_keys(ReturnedEmail::REASONS) as $reason) {
            self::assertMatchesRegularExpression('/\p{Arabic}/u', (string) ($texts['messages.' . $reason] ?? ''), $reason);
        }
        self::assertNull(ReturnedEmail::sentence('The mail server did not accept the message.'));
    }
}
