<?php

declare(strict_types=1);

namespace Tests\Core\Document\Routing;

use PHPUnit\Framework\TestCase;
use Whity\Core\Document\Routing\RouteStepInputs;
use Whity\Core\Document\Routing\RouteStepRefused;
use Whity\Core\Document\Routing\RoutingPresenter;
use Whity\Core\Document\Routing\RoutingRejectedException;

/** #3480: a refusal's code and values reach the screen, beside the sentence as it was. */
final class RoutingRefusalDetailsTest extends TestCase
{
    public function testTheAnswerCarriesTheCodeAndItsValues(): void
    {
        $answer = RoutingPresenter::refused(RoutingRejectedException::because('Ask at most 10 people at once.', ['code' => 'ask_fewer', 'limit' => 10]));
        $body = json_decode($answer->getBody(), true);

        self::assertSame(422, $answer->getStatusCode());
        self::assertSame('Ask at most 10 people at once.', $body['error']);
        self::assertSame(['code' => 'ask_fewer', 'limit' => 10], $body['details']);
    }

    public function testAMissingAnswerNamesWhatToFillIn(): void
    {
        $input = ['key' => 'file_no', 'label' => 'File number', 'label_ar' => null, 'type' => RouteStepInputs::TYPE_TEXT, 'required' => true, 'max_length' => 20];
        try {
            RouteStepInputs::accept([$input], ['file_no' => ' ']);
            self::fail('An empty answer was accepted.');
        } catch (RouteStepRefused $e) {
            self::assertSame('Fill in “File number” before you approve.', $e->getMessage());
            self::assertSame(['code' => 'value_empty', 'label' => 'File number'], $e->details());
        }
    }
}
