<?php

/**
 * Copyright 2024-2026 Wingify Software Pvt. Ltd.
 *
 * Licensed under the Apache License, Version 2.0 (the "License");
 * you may not use this file except in compliance with the License.
 * You may obtain a copy of the License at
 *
 *    http://www.apache.org/licenses/LICENSE-2.0
 *
 * Unless required by applicable law or agreed to in writing, software
 * distributed under the License is distributed on an "AS IS" BASIS,
 * WITHOUT WARRANTIES OR CONDITIONS OF ANY KIND, either express or implied.
 * See the License for the specific language governing permissions and
 * limitations under the License.
 */

namespace wingify;

use PHPUnit\Framework\TestCase;
use wingify\Enums\SdkStatusCodeEnum;

class SdkStatusTest extends TestCase
{
    private function validSettingsJson()
    {
        return json_encode([
            'version' => 1,
            'accountId' => 12345,
            'campaigns' => [],
        ]);
    }

    private function initOptions(array $overrides = [])
    {
        return array_merge([
            'sdkKey' => 'test-sdk-key',
            'accountId' => 12345,
            'settings' => $this->validSettingsJson(),
            'isDebuggerUsed' => true,
            'isUsageStatsDisabled' => true,
        ], $overrides);
    }

    public function testSuccessfulInitNotifiesInitializingThenInitialized()
    {
        $statuses = [];
        $client = Wingify::init($this->initOptions([
            'onStatus' => function ($status) use (&$statuses) {
                $statuses[] = $status;
            },
        ]));

        $this->assertNotNull($client);
        $this->assertEquals(
            [SdkStatusCodeEnum::SDK_INITIALIZING, SdkStatusCodeEnum::SDK_INITIALIZED],
            $statuses
        );
        $this->assertEquals(SdkStatusCodeEnum::SDK_INITIALIZED, $client->getStatus());
    }

    public function testInvalidSettingsReturnsClientWithInitFailed()
    {
        $statuses = [];
        $client = Wingify::init($this->initOptions([
            'settings' => json_encode(['foo' => 'bar']),
            'onStatus' => function ($status) use (&$statuses) {
                $statuses[] = $status;
            },
        ]));

        $this->assertNotNull($client);
        $this->assertEquals(
            [SdkStatusCodeEnum::SDK_INITIALIZING, SdkStatusCodeEnum::SDK_INIT_FAILED],
            $statuses
        );
        $this->assertEquals(SdkStatusCodeEnum::SDK_INIT_FAILED, $client->getStatus());
    }

    public function testOnStatusThrowDoesNotFailInit()
    {
        $client = Wingify::init($this->initOptions([
            'onStatus' => function () {
                throw new \Exception('callback failed');
            },
        ]));

        $this->assertNotNull($client);
        $this->assertEquals(SdkStatusCodeEnum::SDK_INITIALIZED, $client->getStatus());
    }

    public function testTwoClientsKeepIndependentStatus()
    {
        $readyClient = Wingify::init($this->initOptions());
        $failedClient = Wingify::init($this->initOptions([
            'settings' => json_encode(['foo' => 'bar']),
        ]));

        $this->assertEquals(SdkStatusCodeEnum::SDK_INITIALIZED, $readyClient->getStatus());
        $this->assertEquals(SdkStatusCodeEnum::SDK_INIT_FAILED, $failedClient->getStatus());
        $this->assertEquals(SdkStatusCodeEnum::SDK_INITIALIZED, $readyClient->getStatus());
    }

    public function testMissingSdkKeyReturnsNullAndNotifiesInitFailed()
    {
        $statuses = [];
        $client = Wingify::init([
            'accountId' => 12345,
            'onStatus' => function ($status) use (&$statuses) {
                $statuses[] = $status;
            },
        ]);

        $this->assertNull($client);
        $this->assertEquals(
            [SdkStatusCodeEnum::SDK_INITIALIZING, SdkStatusCodeEnum::SDK_INIT_FAILED],
            $statuses
        );
    }

    public function testMissingAccountIdReturnsNullAndNotifiesInitFailed()
    {
        $statuses = [];
        $client = Wingify::init([
            'sdkKey' => 'test-sdk-key',
            'onStatus' => function ($status) use (&$statuses) {
                $statuses[] = $status;
            },
        ]);

        $this->assertNull($client);
        $this->assertEquals(
            [SdkStatusCodeEnum::SDK_INITIALIZING, SdkStatusCodeEnum::SDK_INIT_FAILED],
            $statuses
        );
    }

    public function testSdkStatusCodeEnumValues()
    {
        $this->assertEquals('SDK_INITIALIZING', SdkStatusCodeEnum::SDK_INITIALIZING);
        $this->assertEquals('SDK_INITIALIZED', SdkStatusCodeEnum::SDK_INITIALIZED);
        $this->assertEquals('SDK_INIT_FAILED', SdkStatusCodeEnum::SDK_INIT_FAILED);
        $this->assertEquals(
            [
                SdkStatusCodeEnum::SDK_INITIALIZING,
                SdkStatusCodeEnum::SDK_INITIALIZED,
                SdkStatusCodeEnum::SDK_INIT_FAILED,
            ],
            SdkStatusCodeEnum::getValues()
        );
    }
}
