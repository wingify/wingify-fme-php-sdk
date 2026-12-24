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
use wingify\Constants\Constants;
use wingify\Enums\CampaignTypeEnum;
use wingify\Enums\EventEnum;
use wingify\Models\CampaignModel;
use wingify\Models\FeatureModel;
use wingify\Models\SettingsModel;
use wingify\Models\User\ContextModel;
use wingify\Packages\Logger\Core\LogManager;
use wingify\Packages\NetworkLayer\Manager\NetworkManager;
use wingify\Packages\NetworkLayer\Models\ResponseModel;
use wingify\Packages\SegmentationEvaluator\Evaluators\SegmentEvaluator;
use wingify\Packages\SegmentationEvaluator\Evaluators\SegmentOperandEvaluator;
use wingify\Services\CampaignDecisionService;
use wingify\Services\LoggerService;
use wingify\Services\ServiceContainer;
use wingify\Services\SettingsService;
use wingify\Api\GetFlag;
use wingify\Services\StorageService;
use wingify\Utils\GatewayServiceUtil;
use wingify\Utils\HoldoutUtil;
use wingify\Utils\NetworkUtil;
use wingify\Utils\RuleEvaluationUtil;
use wingify\Utils\SettingsUtil;
use wingify\Utils\UuidUtil;

class CustomAttributeTest extends TestCase
{
    private function toObject($value)
    {
        return json_decode(json_encode($value));
    }

    private function createContext($payload = [])
    {
        $context = new ContextModel();
        $defaults = [
            'id' => 'user-1',
            'uuid' => 'test-uuid'
        ];
        return $context->modelFromDictionary(array_merge($defaults, $payload));
    }

    private function createServiceContainer($settings = null)
    {
        $options = [
            'sdkKey' => 'sdk',
            'accountId' => '1'
        ];
        $logManager = new LogManager([]);
        $loggerService = new LoggerService($logManager);
        $settingsService = new SettingsService($options, $logManager, $loggerService);

        $serviceContainer = new ServiceContainer($options);
        $serviceContainer->setLogManager($logManager);
        $serviceContainer->setLoggerService($loggerService);
        $serviceContainer->setSettingsService($settingsService);
        if ($settings === null) {
            $settings = $this->emptySettings();
        }
        $serviceContainer->setSettings($settings);

        return $serviceContainer;
    }

    private function emptySettings()
    {
        return new SettingsModel($this->toObject([
            'accountId' => '1',
            'sdkKey' => 'sdk',
            'version' => 1,
            'features' => [],
            'campaigns' => []
        ]));
    }

    private function createSegmentEvaluator($contextFields = [])
    {
        $serviceContainer = $this->createServiceContainer();
        $evaluator = new SegmentEvaluator($serviceContainer, $this->createContext($contextFields), null);
        $evaluator->segmentOperandEvaluator = new SegmentOperandEvaluator($serviceContainer);
        return $evaluator;
    }

    private function rollout($segments)
    {
        return (new CampaignModel())->modelFromDictionary($this->toObject([
            'id' => 4,
            'type' => CampaignTypeEnum::ROLLOUT,
            'key' => 'featureFlag4_rolloutRule1',
            'name' => 'Feature Flag 4 : Rollout',
            'ruleKey' => 'rolloutRule1',
            'variations' => [
                [
                    'id' => 1,
                    'name' => 'Rollout',
                    'weight' => 100,
                    'segments' => $segments
                ]
            ]
        ]));
    }

    private function prepareSegmentation($context, $settings = null)
    {
        $serviceContainer = $this->createServiceContainer($settings);
        $serviceContainer->getSegmentationManager()->setContextualData(
            $serviceContainer,
            $this->holdoutFeature(),
            $context
        );
        return $serviceContainer;
    }

    private function variationShownProps($context)
    {
        $networkUtil = new NetworkUtil($this->createServiceContainer());
        $payload = $networkUtil->getTrackUserPayloadData(
            $this->emptySettings(),
            EventEnum::VARIATION_SHOWN,
            4,
            1,
            $context
        );
        return $payload['d']['visitor']['props'];
    }

    private function holdoutFeature()
    {
        return (new FeatureModel())->modelFromDictionary($this->toObject([
            'id' => 4,
            'key' => 'featureFlag4',
            'name' => 'Feature Flag 4',
            'type' => 'FEATURE_FLAG'
        ]));
    }

    private function holdoutSettings($percentTraffic, $segments)
    {
        return new SettingsModel($this->toObject([
            'accountId' => '1',
            'sdkKey' => 'sdk',
            'version' => 1,
            'features' => [],
            'campaigns' => [],
            'holdouts' => [
                [
                    'id' => 9,
                    'name' => 'holdout-1',
                    'isGlobal' => true,
                    'percentTraffic' => $percentTraffic,
                    'featureIds' => [4],
                    'segments' => $segments
                ]
            ]
        ]));
    }

    private function holdoutResult($context, $percentTraffic, $segments, $serviceContainer = null)
    {
        $settings = $this->holdoutSettings($percentTraffic, $segments);
        if ($serviceContainer === null) {
            $serviceContainer = $this->prepareSegmentation($context, $settings);
        } else {
            $serviceContainer->setSettings($settings);
        }

        return HoldoutUtil::getMatchedHoldouts(
            $serviceContainer,
            $this->holdoutFeature(),
            $context,
            []
        );
    }

    public function testCustomAttributesAreAcceptedOnContext()
    {
        $context = $this->createContext([
            'customAttributes' => [
                'plan' => 'gold',
                'tier' => 'enterprise'
            ]
        ]);

        $this->assertEquals(
            [
                'plan' => 'gold',
                'tier' => 'enterprise'
            ],
            $context->getCustomAttributes()
        );
    }

    public function testCustomAttributeOperatorsMatchCustomVariables()
    {
        $evaluator = $this->createSegmentEvaluator();
        $evaluator->context->setCustomAttributes([
            'age' => '21',
            'plan' => 'Gold'
        ]);

        $this->assertTrue($evaluator->isSegmentationValid(
            $this->toObject(['custom_attribute' => ['plan' => 'lower(gold)']]),
            []
        ));
        $this->assertTrue($evaluator->isSegmentationValid(
            $this->toObject(['custom_attribute' => ['age' => 'gt(18)']]),
            []
        ));
        $this->assertFalse($evaluator->isSegmentationValid(
            $this->toObject(['custom_attribute' => ['plan' => 'silver']]),
            []
        ));
        $this->assertFalse($evaluator->isSegmentationValid(
            $this->toObject(['custom_variable' => ['plan' => 'Gold']]),
            []
        ));
    }

    public function testCustomAttributeInlistUsesListId()
    {
        $capturedQuery = null;
        $response = new ResponseModel();
        $response->setData(true);

        $networkManager = $this->createMock(NetworkManager::class);
        $networkManager->method('get')->willReturnCallback(function ($request) use (&$capturedQuery, $response) {
            $capturedQuery = $request->getQuery();
            return $response;
        });

        $serviceContainer = $this->createServiceContainer();
        $serviceContainer->getSettingsService()->isGatewayServiceProvided = true;
        $serviceContainer->setNetworkManager($networkManager);

        $evaluator = new SegmentEvaluator(
            $serviceContainer,
            $this->createContext(['customAttributes' => ['plan' => 'gold']]),
            null
        );
        $evaluator->segmentOperandEvaluator = new SegmentOperandEvaluator($serviceContainer);

        $matched = $evaluator->isSegmentationValid(
            $this->toObject(['custom_attribute' => ['plan' => 'inlist(list-1)']]),
            []
        );

        $this->assertTrue($matched);
        $this->assertEquals('list-1', $capturedQuery->listId);
        $this->assertEquals('gold', $capturedQuery->attribute);
    }

    public function testCustomAttributeAndOrNotConditions()
    {
        $evaluator = $this->createSegmentEvaluator();
        $evaluator->context->setCustomAttributes([
            'plan' => 'gold',
            'tier' => 'enterprise',
            'age' => '21'
        ]);

        $this->assertTrue($evaluator->isSegmentationValid(
            $this->toObject([
                'and' => [
                    ['custom_attribute' => ['plan' => 'gold']],
                    ['custom_attribute' => ['tier' => 'enterprise']]
                ]
            ]),
            []
        ));
        $this->assertFalse($evaluator->isSegmentationValid(
            $this->toObject([
                'and' => [
                    ['custom_attribute' => ['plan' => 'gold']],
                    ['custom_attribute' => ['tier' => 'starter']]
                ]
            ]),
            []
        ));

        $this->assertTrue($evaluator->isSegmentationValid(
            $this->toObject([
                'or' => [
                    ['custom_attribute' => ['plan' => 'silver']],
                    ['custom_attribute' => ['tier' => 'enterprise']]
                ]
            ]),
            []
        ));
        $this->assertTrue($evaluator->isSegmentationValid(
            $this->toObject([
                'or' => [
                    ['custom_attribute' => ['plan' => 'silver']],
                    ['custom_variable' => ['age' => '18']]
                ]
            ]),
            ['age' => '18']
        ));
        $this->assertFalse($evaluator->isSegmentationValid(
            $this->toObject([
                'or' => [
                    ['custom_attribute' => ['plan' => 'silver']],
                    ['custom_variable' => ['age' => '18']]
                ]
            ]),
            ['age' => '21']
        ));
        $this->assertFalse($evaluator->isSegmentationValid(
            $this->toObject([
                'or' => [
                    ['custom_attribute' => ['plan' => 'silver']],
                    ['custom_attribute' => ['tier' => 'starter']]
                ]
            ]),
            []
        ));

        $this->assertTrue($evaluator->isSegmentationValid(
            $this->toObject(['not' => ['custom_attribute' => ['plan' => 'free']]]),
            []
        ));
        $this->assertFalse($evaluator->isSegmentationValid(
            $this->toObject(['not' => ['custom_attribute' => ['plan' => 'gold']]]),
            []
        ));

        $this->assertTrue($evaluator->isSegmentationValid(
            $this->toObject([
                'and' => [
                    [
                        'or' => [
                            ['custom_attribute' => ['plan' => 'gold']],
                            ['custom_attribute' => ['plan' => 'silver']]
                        ]
                    ],
                    ['not' => ['custom_attribute' => ['tier' => 'starter']]]
                ]
            ]),
            []
        ));
    }

    public function testPassingPreSegmentAddsCustomAttributesToVariationShown()
    {
        $context = $this->createContext(['customVariables' => ['age' => '18']]);
        $context->setCustomAttributes(['plan' => 'gold']);
        $context->setPostSegmentationVariables(['age']);
        $serviceContainer = $this->prepareSegmentation($context);

        $passed = (new CampaignDecisionService())->getPreSegmentationDecision(
            $this->rollout(['or' => [['custom_attribute' => ['plan' => 'gold']]]]),
            $context,
            $serviceContainer
        );

        $this->assertTrue($passed);
        $this->assertContains('plan', $context->getPostSegmentationVariables());
        $this->assertContains('age', $context->getPostSegmentationVariables());

        $props = $this->variationShownProps($context);
        $this->assertEquals('gold', $props['plan']);
        $this->assertEquals('18', $props['age']);
    }

    public function testFailingPreSegmentDoesNotAddCustomAttributes()
    {
        $context = $this->createContext();
        $context->setCustomAttributes(['plan' => 'silver']);
        $serviceContainer = $this->prepareSegmentation($context);

        $passed = (new CampaignDecisionService())->getPreSegmentationDecision(
            $this->rollout(['or' => [['custom_attribute' => ['plan' => 'gold']]]]),
            $context,
            $serviceContainer
        );

        $this->assertFalse($passed);
        $this->assertEquals([], $context->getPostSegmentationVariables() ?: []);
    }

    public function testEmptySegmentAddsEveryCustomAttribute()
    {
        $context = $this->createContext();
        $context->setCustomAttributes([
            'plan' => 'gold',
            'tier' => 'enterprise'
        ]);
        $serviceContainer = $this->prepareSegmentation($context);

        $passed = (new CampaignDecisionService())->getPreSegmentationDecision(
            $this->rollout((object) []),
            $context,
            $serviceContainer
        );

        $this->assertTrue($passed);
        $this->assertEquals(['plan', 'tier'], $context->getPostSegmentationVariables());
    }

    public function testSharedKeySendsCustomVariableValue()
    {
        $context = $this->createContext([
            'customVariables' => [
                'plan' => 'free',
                'age' => '18'
            ],
            'customAttributes' => [
                'plan' => 'gold',
                'tier' => 'enterprise'
            ]
        ]);
        $context->setPostSegmentationVariables(['plan', 'age', 'tier']);

        $props = $this->variationShownProps($context);
        $this->assertEquals('free', $props['plan']);
        $this->assertEquals('18', $props['age']);
        $this->assertEquals('enterprise', $props['tier']);
    }

    public function testInHoldoutSendsCustomAttributesOnVariationShown()
    {
        $context = $this->createContext();
        $context->setCustomAttributes([
            'plan' => 'gold',
            'tier' => 'enterprise'
        ]);
        $serviceContainer = $this->prepareSegmentation($context);

        $result = $this->holdoutResult(
            $context,
            100,
            ['or' => [['custom_attribute' => ['plan' => 'gold']]]],
            $serviceContainer
        );

        $this->assertCount(1, $result['matchedHoldouts']);
        $this->assertEquals(['plan', 'tier'], $context->getPostSegmentationVariables());
        $payload = $result['holdoutPayloads'][0];
        $this->assertEquals(Constants::VARIATION_IS_PART_OF_HOLDOUT, $payload['d']['event']['props']['variation']);
        $this->assertEquals('gold', $payload['d']['visitor']['props']['plan']);
        $this->assertEquals('enterprise', $payload['d']['visitor']['props']['tier']);
    }

    public function testNotInHoldoutDueToTrafficStillSendsCustomAttributes()
    {
        $context = $this->createContext();
        $context->setCustomAttributes([
            'plan' => 'gold',
            'tier' => 'enterprise'
        ]);
        $serviceContainer = $this->prepareSegmentation($context);

        $result = $this->holdoutResult(
            $context,
            0,
            ['or' => [['custom_attribute' => ['plan' => 'gold']]]],
            $serviceContainer
        );

        $this->assertCount(0, $result['matchedHoldouts']);
        $this->assertCount(1, $result['notMatchedHoldouts']);
        $this->assertEquals(['plan', 'tier'], $context->getPostSegmentationVariables());
        $payload = $result['holdoutPayloads'][0];
        $this->assertEquals(Constants::VARIATION_NOT_PART_OF_HOLDOUT, $payload['d']['event']['props']['variation']);
        $this->assertEquals('gold', $payload['d']['visitor']['props']['plan']);
        $this->assertEquals('enterprise', $payload['d']['visitor']['props']['tier']);
    }

    public function testHoldoutCustomAttributeUsesCurrentUserWhenStoredContextIsStale()
    {
        $staleContext = $this->createContext(['customAttributes' => ['plan' => 'silver']]);
        $currentContext = $this->createContext([
            'id' => 'user-2',
            'uuid' => 'test-uuid-2',
            'customAttributes' => [
                'plan' => 'gold',
                'tier' => 'enterprise'
            ]
        ]);
        $serviceContainer = $this->prepareSegmentation($staleContext);

        $result = $this->holdoutResult(
            $currentContext,
            0,
            ['or' => [['custom_attribute' => ['plan' => 'gold']]]],
            $serviceContainer
        );

        $this->assertEquals(['plan', 'tier'], $currentContext->getPostSegmentationVariables());
        $this->assertEquals([], $staleContext->getPostSegmentationVariables() ?: []);
        $this->assertEquals('gold', $result['holdoutPayloads'][0]['d']['visitor']['props']['plan']);
        $this->assertEquals('enterprise', $result['holdoutPayloads'][0]['d']['visitor']['props']['tier']);
    }

    public function testNotInHoldoutDueToFailedSegmentStillSendsCustomAttributes()
    {
        $context = $this->createContext();
        $context->setCustomAttributes(['plan' => 'silver']);
        $serviceContainer = $this->prepareSegmentation($context);

        $result = $this->holdoutResult(
            $context,
            100,
            ['or' => [['custom_attribute' => ['plan' => 'gold']]]],
            $serviceContainer
        );

        $this->assertCount(0, $result['matchedHoldouts']);
        $this->assertCount(1, $result['notMatchedHoldouts']);
        $this->assertEquals(['plan'], $context->getPostSegmentationVariables());
        $payload = $result['holdoutPayloads'][0];
        $this->assertEquals(Constants::VARIATION_NOT_PART_OF_HOLDOUT, $payload['d']['event']['props']['variation']);
        $this->assertEquals('silver', $payload['d']['visitor']['props']['plan']);
    }

    public function testCustomAttributeInlistRequiresGateway()
    {
        $rolloutCampaign = (new CampaignModel())->modelFromDictionary($this->toObject([
            'id' => 4,
            'type' => CampaignTypeEnum::ROLLOUT,
            'key' => 'featureFlag4_rolloutRule1',
            'name' => 'Feature Flag 4 : Rollout',
            'variations' => [
                [
                    'id' => 1,
                    'name' => 'Rollout',
                    'weight' => 100,
                    'segments' => [
                        'or' => [
                            ['custom_attribute' => ['plan' => 'inlist(list-1)']]
                        ]
                    ]
                ]
            ]
        ]));

        $settings = new SettingsModel($this->toObject([
            'accountId' => '1',
            'sdkKey' => 'sdk',
            'version' => 1,
            'features' => [
                [
                    'id' => 4,
                    'key' => 'featureFlag4',
                    'name' => 'Feature Flag 4',
                    'type' => 'FEATURE_FLAG'
                ]
            ],
            'campaigns' => [],
            'holdouts' => [
                [
                    'id' => 9,
                    'name' => 'holdout-1',
                    'isGlobal' => true,
                    'percentTraffic' => 100,
                    'segments' => [
                        'or' => [
                            ['custom_attribute' => ['region' => 'inlist(list-2)']]
                        ]
                    ]
                ]
            ]
        ]));

        $settings->getFeatures()[0]->setRulesLinkedCampaign([$rolloutCampaign]);
        GatewayServiceUtil::addIsGatewayServiceRequiredFlag($settings);

        $this->assertTrue($settings->getFeatures()[0]->getIsGatewayServiceRequired());
        $this->assertTrue($settings->getHoldouts()[0]->getIsGatewayServiceRequired());
    }

    private function featureForRule()
    {
        return (new FeatureModel())->modelFromDictionary($this->toObject([
            'id' => 4,
            'key' => 'featureFlag4',
            'name' => 'Feature Flag 4',
            'type' => 'FEATURE_FLAG'
        ]));
    }

    private function prepareRuleEvaluation($context, $feature)
    {
        $serviceContainer = $this->prepareSegmentation($context);
        $serviceContainer->getSegmentationManager()->setContextualData(
            $serviceContainer,
            $feature,
            $context
        );
        return $serviceContainer;
    }

    private function evaluateForcedPayload($campaign, $userId, $customAttributes)
    {
        $context = $this->createContext([
            'id' => $userId,
            'customAttributes' => $customAttributes
        ]);
        $feature = $this->featureForRule();
        $serviceContainer = $this->prepareRuleEvaluation($context, $feature);
        $evaluatedFeatureMap = [];
        $megGroupWinnerCampaigns = [];
        $decision = [];
        $result = RuleEvaluationUtil::evaluateRule(
            $serviceContainer,
            $feature,
            $campaign,
            $context,
            $evaluatedFeatureMap,
            $megGroupWinnerCampaigns,
            new StorageService(),
            $decision
        );

        return [
            'context' => $context,
            'payload' => $result['payload']
        ];
    }

    public function testForcedRolloutUserAddsCustomAttributesToVariationShown()
    {
        $userId = 'forced_on_user';
        $hashed = UuidUtil::getUUID($userId, '1');
        $campaign = $this->rollout([
            'or' => [
                ['custom_variable' => ['price' => '999']]
            ]
        ]);
        $campaign->setIsForcedVariationEnabled(true);
        $variations = $campaign->getVariations();
        $variations[0]->setWhitelistedSegments($this->toObject([
            'or' => [
                ['user' => $hashed]
            ]
        ]));

        $result = $this->evaluateForcedPayload($campaign, $userId, [
            'plan' => 'gold',
            'tier' => 'enterprise'
        ]);

        $this->assertNotNull($result['payload']);
        $this->assertEquals(['plan', 'tier'], $result['context']->getPostSegmentationVariables());
        $this->assertEquals('gold', $result['payload']['d']['visitor']['props']['plan']);
        $this->assertEquals('enterprise', $result['payload']['d']['visitor']['props']['tier']);
    }

    public function testForcedExperimentUserAddsCustomAttributesToVariationShown()
    {
        $campaign = (new CampaignModel())->modelFromDictionary($this->toObject([
            'id' => 4,
            'type' => CampaignTypeEnum::AB,
            'key' => 'featureFlag4_testingRule1',
            'name' => 'Feature Flag 4 : Testing',
            'ruleKey' => 'testingRule1',
            'isForcedVariationEnabled' => true,
            'percentTraffic' => 100,
            'segments' => [
                'or' => [
                    ['custom_attribute' => ['textplanb' => 'premium']]
                ]
            ],
            'variations' => [
                [
                    'id' => 1,
                    'name' => 'Default',
                    'weight' => 50,
                    'segments' => [
                        'or' => [
                            ['user' => 'qa-forced-1']
                        ]
                    ]
                ],
                [
                    'id' => 2,
                    'name' => 'Variation-1',
                    'weight' => 50,
                    'segments' => []
                ]
            ]
        ]));

        $result = $this->evaluateForcedPayload($campaign, 'qa-forced-1', [
            'textplanb' => 'premium'
        ]);

        $this->assertNotNull($result['payload']);
        $this->assertContains('textplanb', $result['context']->getPostSegmentationVariables());
        $this->assertEquals('premium', $result['payload']['d']['visitor']['props']['textplanb']);
        $this->assertEquals(1, $result['payload']['d']['event']['props']['variation']);
    }

    private function impactSettings()
    {
        return [
            'version' => 1,
            'sdkKey' => 'sdk',
            'accountId' => '1',
            'features' => [
                [
                    'status' => 'ON',
                    'name' => 'Impact Feature',
                    'id' => 1,
                    'key' => 'qa-impact',
                    'type' => 'FEATURE_FLAG',
                    'impactCampaign' => [
                        'campaignId' => 5,
                        'type' => 'FLAG_IMPACT'
                    ],
                    'rules' => [
                        [
                            'ruleKey' => 'rolloutRule1',
                            'type' => 'FLAG_ROLLOUT',
                            'variationId' => 1,
                            'campaignId' => 3
                        ]
                    ],
                    'metrics' => [
                        [
                            'identifier' => 'custom1',
                            'id' => 1,
                            'type' => 'REVENUE_TRACKING'
                        ]
                    ]
                ]
            ],
            'campaigns' => [
                [
                    'status' => 'RUNNING',
                    'id' => 3,
                    'key' => 'qa-impact_rolloutRule1',
                    'name' => 'qa-impact_rolloutRule1',
                    'type' => 'FLAG_ROLLOUT',
                    'isForcedVariationEnabled' => false,
                    'percentTraffic' => 100,
                    'segments' => [],
                    'variations' => [
                        [
                            'id' => 1,
                            'name' => 'Rollout',
                            'weight' => 100,
                            'segments' => [
                                'or' => [
                                    [
                                        'custom_attribute' => [
                                            'textplanb' => 'premium'
                                        ]
                                    ]
                                ]
                            ],
                            'variables' => []
                        ]
                    ]
                ]
            ]
        ];
    }

    private function getFlagForImpact($contextPayload)
    {
        $capturedEvents = [];
        $networkManager = $this->createMock(NetworkManager::class);
        $networkManager->method('getRetryConfig')->willReturn(Constants::DEFAULT_RETRY_CONFIG);
        $networkManager->method('post')->willReturnCallback(function ($request) use (&$capturedEvents) {
            $body = $request->getBody();
            if (isset($body['ev']) && is_array($body['ev'])) {
                foreach ($body['ev'] as $event) {
                    $capturedEvents[] = $event;
                }
            }
            $response = new ResponseModel();
            $response->setStatusCode(200);
            return $response;
        });

        $serviceContainer = $this->createServiceContainer();
        $serviceContainer->setNetworkManager($networkManager);
        $client = (object) [
            'settings' => null,
            'originalSettings' => null
        ];
        SettingsUtil::setSettingsAndAddCampaignsToRules(
            $this->toObject($this->impactSettings()),
            $client,
            $serviceContainer->getLogManager()
        );
        $serviceContainer->setSettings($client->settings);

        $context = $this->createContext($contextPayload);
        $flag = (new GetFlag())->get('qa-impact', $context, $serviceContainer);

        return [
            'flag' => $flag,
            'context' => $context,
            'payloads' => $capturedEvents
        ];
    }

    private function payloadForCampaign($payloads, $campaignId)
    {
        foreach ($payloads as $payload) {
            if (isset($payload['d']['event']['props']['id']) && (int) $payload['d']['event']['props']['id'] === $campaignId) {
                return $payload;
            }
        }
        return null;
    }

    public function testImpactAnalysisFailedTargetingIncludesCustomAttributes()
    {
        $result = $this->getFlagForImpact([
            'id' => 'qa-impact-off',
            'customAttributes' => ['textplanb' => 'basic']
        ]);

        $this->assertFalse($result['flag']->isEnabled());
        $impact = $this->payloadForCampaign($result['payloads'], 5);
        $this->assertNotNull($impact);
        $this->assertEquals(1, $impact['d']['event']['props']['variation']);
        $this->assertEquals('basic', $impact['d']['visitor']['props']['textplanb']);
    }

    public function testImpactAnalysisEnabledUserIncludesCustomAttributes()
    {
        $result = $this->getFlagForImpact([
            'id' => 'qa-impact-on',
            'customAttributes' => ['textplanb' => 'premium']
        ]);

        $this->assertTrue($result['flag']->isEnabled());
        $impact = $this->payloadForCampaign($result['payloads'], 5);
        $this->assertNotNull($impact);
        $this->assertEquals(2, $impact['d']['event']['props']['variation']);
        $this->assertEquals('premium', $impact['d']['visitor']['props']['textplanb']);
    }
}
