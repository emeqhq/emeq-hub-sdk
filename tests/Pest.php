<?php

declare(strict_types=1);

use Emeq\HubSdk\Tests\BookingTestCase;
use Emeq\HubSdk\Tests\RoutesEnabledTestCase;
use Emeq\HubSdk\Tests\TestCase;

uses(BookingTestCase::class)->in('Feature/Booking');
uses(TestCase::class)->in('Feature/HubClientTest.php');
uses(TestCase::class)->in('Feature/HubMockTest.php');
uses(TestCase::class)->in('Feature/ItheorieTest.php');
uses(TestCase::class)->in('Feature/ExtractionTest.php');
uses(TestCase::class)->in('Feature/ConnectionsTest.php');
uses(TestCase::class)->in('Feature/MicrosoftTest.php');
uses(TestCase::class)->in('Feature/HubDoctorTest.php');
uses(TestCase::class)->in('Feature/WebhookProcessingTest.php');
uses(TestCase::class)->in('Feature/PublishAssetsTest.php');
uses(TestCase::class)->in('Feature/WebhookClientConfigTest.php');
uses(TestCase::class)->in('Unit');
uses(RoutesEnabledTestCase::class)->in('Feature/IntegrationRoutesTest.php');
