<?php

declare(strict_types=1);

use Qopli\SdkLaravel\Tests\BookingTestCase;
use Qopli\SdkLaravel\Tests\RoutesEnabledTestCase;
use Qopli\SdkLaravel\Tests\TestCase;

uses(BookingTestCase::class)->in('Feature/Booking');
uses(TestCase::class)->in('Feature/AccountsTest.php');
uses(TestCase::class)->in('Feature/HubClientTest.php');
uses(TestCase::class)->in('Feature/HubMockTest.php');
uses(TestCase::class)->in('Feature/ItheorieTest.php');
uses(TestCase::class)->in('Feature/ExtractionTest.php');
uses(TestCase::class)->in('Feature/ConnectionsTest.php');
uses(TestCase::class)->in('Feature/MailTest.php');
uses(TestCase::class)->in('Feature/IdentityTest.php');
uses(TestCase::class)->in('Feature/QopliDoctorTest.php');
uses(TestCase::class)->in('Feature/WebhookProcessingTest.php');
uses(TestCase::class)->in('Feature/PublishAssetsTest.php');
uses(TestCase::class)->in('Feature/WebhookClientConfigTest.php');
uses(TestCase::class)->in('Unit');
uses(RoutesEnabledTestCase::class)->in('Feature/IntegrationRoutesTest.php');
