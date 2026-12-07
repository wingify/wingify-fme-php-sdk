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

namespace wingify\Utils;

use wingify\Enums\CampaignTypeEnum;
use wingify\Enums\StatusEnum;
use wingify\Models\CampaignModel;
use wingify\Models\FeatureModel;
use wingify\Models\VariationModel;
use wingify\Models\SettingsModel;
use wingify\Models\User\ContextModel;
use wingify\Packages\Logger\Core\LogManager;
use wingify\Services\CampaignDecisionService;
use wingify\Services\StorageService;
use wingify\Services\ServiceContainer;
use wingify\Packages\DecisionMaker\DecisionMaker;
use wingify\Packages\SegmentationEvaluator\Core\SegmentationManager;
use wingify\Constants\Constants;
use wingify\Decorators\StorageDecorator;

class DecisionUtil
{
    public static function checkWhitelistingAndPreSeg(
        ServiceContainer $serviceContainer,
        FeatureModel $feature,
        CampaignModel $campaign,
        ContextModel $context,
        &$evaluatedFeatureMap,
        &$megGroupWinnerCampaigns,
        StorageService $storageService,
        &$decision
    ) {
        $wingifyUserId = UuidUtil::getUUID((string)$context->getId(), $serviceContainer->getSettings()->getAccountId());
        $campaignId = $campaign->getId();

        // Force-user lists for testing, rollout, and personalize rules
        if (self::isForceWhitelistingEligible($campaign)) {
            $context->setVariationTargetingVariables(array_merge(
                $context->getVariationTargetingVariables() ?? [],
                ['_wingifyUserId' => self::forceMatchUserId($campaign, $context->getId(), $wingifyUserId)]
            ));
            $decision['variationTargetingVariables'] = $context->getVariationTargetingVariables();

            if ($campaign->getIsForcedVariationEnabled()) {
                // Rollout Force Off: hard-exclude the user from this rollout rule
                if ($campaign->getType() === CampaignTypeEnum::ROLLOUT
                    && self::isUserOnRolloutForceOffList($campaign, $context, $serviceContainer)) {
                    $serviceContainer->getLoggerService()->info('WHITELISTING_FORCED_OFF', [
                        'userId' => CampaignUtil::getUserIdForLogging($context),
                        'ruleType' => self::forceRuleTypeLabel($campaign),
                        'campaignKey' => self::forceCampaignKey($campaign)
                    ]);
                    return [false, null];
                }

                $whitelistedVariation = self::_checkCampaignWhitelisting($serviceContainer, $campaign, $context);
                if ($whitelistedVariation && !empty($whitelistedVariation)) {
                    return [true, $whitelistedVariation];
                }
            } else {
                $serviceContainer->getLoggerService()->info('WHITELISTING_SKIP', [
                    'ruleType' => self::forceRuleTypeLabel($campaign),
                    'campaignKey' => self::forceCampaignKey($campaign),
                    'variation' => '',
                    'userId' => CampaignUtil::getUserIdForLogging($context)
                ]);
            }
        }

        // userlist segment is also available for campaign pre segmentation
        $context->setCustomVariables(array_merge(
            $context->getCustomVariables() ?? [],
            ['_wingifyUserId' => $campaign->getIsUserListEnabled() ? $wingifyUserId : $context->getId()]
        ));
        $decision['customVariables'] = $context->getCustomVariables();

        // Check if Rule being evaluated is part of Mutually Exclusive Group
        $groupDetails = CampaignUtil::getGroupDetailsIfCampaignPartOfIt($serviceContainer->getSettings(),$campaign->getId(), $campaign->getType() === CampaignTypeEnum::PERSONALIZE ? $campaign->getVariations()[0]->getId() : null);

        if (is_array($groupDetails) && isset($groupDetails['groupId'])) {
            $groupWinnerCampaignId = $megGroupWinnerCampaigns[$groupDetails['groupId']] ?? null;
        } else  {
            $groupWinnerCampaignId = null;
        }

        if ($groupWinnerCampaignId) {
            if ($campaign->getType() === CampaignTypeEnum::AB) {
                if ($groupWinnerCampaignId === $campaignId) {
                    return [true, null];
                }
            } else if ($campaign->getType() === CampaignTypeEnum::PERSONALIZE) {
                if ($groupWinnerCampaignId === $campaignId . '_' . $campaign->getVariations()[0]->getId()) {
                    return [true, null];
                }
            }
            return [false, null];
        } else {
            if (!empty($groupDetails) && isset($groupDetails['groupId'])) {
                $storedData = (new StorageDecorator())->getFeatureFromStorage(
                    Constants::WINGIFY_META_MEG_PREFIX . $groupDetails['groupId'],
                    $context,
                    $storageService,
                    $serviceContainer
                );
                if ($storedData && isset($storedData['experimentKey']) && isset($storedData['experimentId'])) {
                    $serviceContainer->getLogManager()->info(
                        "MEG_CAMPAIGN_FOUND_IN_STORAGE: Campaign:{$storedData['experimentKey']} found in storage for User:{$context->getId()}"
                    );
                    if ($storedData['experimentId'] == $campaignId) {
                        if ($campaign->getType() === CampaignTypeEnum::PERSONALIZE) {
                            if ($storedData['experimentVariationId'] == $campaign->getVariations()[0]->getId()) {
                                return [true, null];
                            } else {
                                $megGroupWinnerCampaigns[$groupDetails['groupId']] = $storedData['experimentId'] . '_' . $storedData['experimentVariationId'];
                                return [false, null];
                            }
                        } else {
                            return [true, null];
                        }
                    }
                    if ($storedData['experimentVariationId'] != -1) {
                        $megGroupWinnerCampaigns[$groupDetails['groupId']] = $storedData['experimentId'] . '_' . $storedData['experimentVariationId'];
                    } else {
                        $megGroupWinnerCampaigns[$groupDetails['groupId']] = $storedData['experimentId'];
                    }
                    return [false, null];
                }
            }
        }

        // If Whitelisting is skipped/failed and campaign not part of any MEG Groups
        // Check campaign's pre-segmentation
        $isPreSegmentationPassed = (new CampaignDecisionService())->getPreSegmentationDecision($campaign, $context, $serviceContainer);

        if ($isPreSegmentationPassed && isset($groupDetails['groupId'])) {
            $winnerCampaign = MegUtil::evaluateGroups(
                $serviceContainer,
                $feature,
                $groupDetails['groupId'],
                $evaluatedFeatureMap,
                $context,
                $storageService
            );
            if ($winnerCampaign && $winnerCampaign->getId() === $campaignId) {
                if ($winnerCampaign->getType() === CampaignTypeEnum::AB) {
                    return [true, null];
                } else {
                    if ($winnerCampaign->getVariations()[0]->getId() === $campaign->getVariations()[0]->getId()) {
                        return [true, null];
                    } else {
                        $megGroupWinnerCampaigns[$groupDetails['groupId']] = $winnerCampaign->getId() . '_' . $winnerCampaign->getVariations()[0]->getId();
                        return [false, null];
                    }
                }
            } else if ($winnerCampaign) {
                if ($winnerCampaign->getType() === CampaignTypeEnum::AB) {
                    $megGroupWinnerCampaigns[$groupDetails['groupId']] = $winnerCampaign->getId();
                } else {
                    $megGroupWinnerCampaigns[$groupDetails['groupId']] = $winnerCampaign->getId() . '_' . $winnerCampaign->getVariations()[0]->getId();
                }
                return [false, null];
            }
            $megGroupWinnerCampaigns[$groupDetails['groupId']] = -1;
            return [false, null];
        }
        
        return [$isPreSegmentationPassed, null];
    }

    public static function evaluateTrafficAndGetVariation(ServiceContainer $serviceContainer, CampaignModel $campaign, ContextModel $context)
    {
        $settings = $serviceContainer->getSettings();
        $logManager = $serviceContainer->getLogManager();

        $variation = (new CampaignDecisionService())->getVariationAlloted($context, $settings->getAccountId(), $campaign, $serviceContainer);
        $campaignKey = $campaign->getType() === CampaignTypeEnum::AB ? $campaign->getKey() : $campaign->getName() . '_' . $campaign->getRuleKey();
        $userIdForLogging = CampaignUtil::getUserIdForLogging($context);

        if (!$variation) {
            $logManager->info(
                "USER_CAMPAIGN_BUCKET_INFO: Campaign:{$campaignKey} User:{$userIdForLogging} did not get any variation"
            );
            return null;
        }

        $logManager->info(
            "USER_CAMPAIGN_BUCKET_INFO: Campaign:{$campaignKey} User:{$userIdForLogging} got variation:{$variation->getKey()}"
        );

        return $variation;
    }

    /******************
     * PRIVATE METHODS
     ******************/

    private static function _checkCampaignWhitelisting(ServiceContainer $serviceContainer, CampaignModel $campaign, ContextModel $context)
    {
        $whitelistingResult = self::_evaluateWhitelisting($serviceContainer, $campaign, $context);
        $status = $whitelistingResult ? StatusEnum::PASSED : StatusEnum::FAILED;
        $variationString = $whitelistingResult ? $whitelistingResult['variation']->getKey() : '';
        
        $serviceContainer->getLoggerService()->info('WHITELISTING_STATUS', [
            'campaignKey' => self::forceCampaignKey($campaign),
            'userId' => CampaignUtil::getUserIdForLogging($context),
            'ruleType' => self::forceRuleTypeLabel($campaign),
            'status' => $status,
            'variationString' => $variationString
        ]);

        return $whitelistingResult;
    }

    /**
     * Routes whitelisting evaluation based on campaign type.
     *
     * @param ServiceContainer $serviceContainer Service container
     * @param CampaignModel $campaign Campaign being evaluated
     * @param ContextModel $context User context
     * @return array|null Whitelisting result map or null when no match
     */
    private static function _evaluateWhitelisting(ServiceContainer $serviceContainer, CampaignModel $campaign, ContextModel $context)
    {
        // Evaluate Force On lists for rollout and personalize campaigns
        if ($campaign->getType() === CampaignTypeEnum::ROLLOUT
            || $campaign->getType() === CampaignTypeEnum::PERSONALIZE) {
            return self::evaluateVariationWhitelistedSegments($serviceContainer, $campaign, $context);
        }

        return self::evaluateTestingWhitelistedSegments($serviceContainer, $campaign, $context);
    }

    /**
     * Evaluates Force On lists for testing rules via variation segments.
     *
     * @param ServiceContainer $serviceContainer Service container
     * @param CampaignModel $campaign Testing campaign
     * @param ContextModel $context User context
     * @return array|null Whitelisting result map or null when no match
     */
    private static function evaluateTestingWhitelistedSegments(
        ServiceContainer $serviceContainer,
        CampaignModel $campaign,
        ContextModel $context
    ) {
        $targetedVariations = [];
        $segmentationManager = $serviceContainer->getSegmentationManager();

        // Walk each testing variation and collect those whose force segments match
        foreach ($campaign->getVariations() as $variation) {
            $variationSegments = $variation->getSegments();

            // Empty segment object means this variation has no force list
            if (DataTypeUtil::isObject($variationSegments) && empty((array) $variationSegments)) {
                $serviceContainer->getLoggerService()->info('WHITELISTING_SKIP', [
                    'ruleType' => self::forceRuleTypeLabel($campaign),
                    'campaignKey' => self::forceCampaignKey($campaign),
                    'variation' => $variation->getKey(),
                    'userId' => CampaignUtil::getUserIdForLogging($context)
                ]);
                continue;
            }

            // Evaluate force segments against variation targeting variables
            if (DataTypeUtil::isObject($variationSegments)) {
                $isVariationForceMatched = $segmentationManager->validateSegmentation(
                    $variationSegments,
                    $context->getVariationTargetingVariables()
                );

                if ($isVariationForceMatched) {
                    $targetedVariations[] = clone $variation;
                }
            }
        }

        // More than one forced variation — scale weights and bucket among them
        if (count($targetedVariations) > 1) {
            CampaignUtil::scaleVariationWeights($targetedVariations);
            $currentAllocation = 0;
            $variationCount = count($targetedVariations);
            for ($variationIndex = 0; $variationIndex < $variationCount; $variationIndex++) {
                $stepFactor = CampaignUtil::assignRangeValues($targetedVariations[$variationIndex], $currentAllocation);
                $currentAllocation += $stepFactor;
            }
            $whitelistedVariation = (new CampaignDecisionService())->getVariation(
                $targetedVariations,
                (new DecisionMaker())->calculateBucketValue(
                    CampaignUtil::getBucketingSeed(CampaignUtil::getBucketingId($context), $campaign, null)
                )
            );
        } else {
            // Zero or one match — use the single variation when present
            $whitelistedVariation = $targetedVariations[0] ?? null;
        }

        if ($whitelistedVariation) {
            return [
                'variation' => $whitelistedVariation,
                'variationName' => $whitelistedVariation->getName(),
                'variationId' => $whitelistedVariation->getId(),
            ];
        }

        return null;
    }

    /**
     * Evaluates Force On lists for rollout and personalize via whitelistedSegments.
     *
     * @param ServiceContainer $serviceContainer Service container
     * @param CampaignModel $campaign Rollout or personalize campaign
     * @param ContextModel $context User context
     * @return array|null Whitelisting result map or null when no match
     */
    private static function evaluateVariationWhitelistedSegments(
        ServiceContainer $serviceContainer,
        CampaignModel $campaign,
        ContextModel $context
    ) {
        $variations = $campaign->getVariations();
        if (empty($variations)) {
            return null;
        }

        // Force lists live on the first (only) variation for rollout and personalize
        $variation = $variations[0];
        $whitelistSegments = $variation->getWhitelistedSegments();

        // Nothing to evaluate when the force-list DSL is missing or empty
        if (DataTypeUtil::isNull($whitelistSegments) || empty((array) $whitelistSegments)) {
            $serviceContainer->getLoggerService()->info('WHITELISTING_SKIP', [
                'ruleType' => self::forceRuleTypeLabel($campaign),
                'campaignKey' => self::forceCampaignKey($campaign),
                'variation' => '',
                'userId' => CampaignUtil::getUserIdForLogging($context)
            ]);
            return null;
        }

        // Rollout Force Off is encoded as "not" and is already handled upstream as a hard exclude.
        // Leaving "not" here would Force On every user who is simply not on the Force Off list.
        // Personalize supports Force On only, so any "not" is dropped rather than inverted.
        $forceOnSegments = self::stripForceOffNotOperands($whitelistSegments);
        if (DataTypeUtil::isNull($forceOnSegments) || empty((array) $forceOnSegments)) {
            // After removing Force Off clauses, nothing remains to match as Force On
            return null;
        }

        // Match hashed _wingifyUserId against the Force On clauses only
        $isForceOnMatched = $serviceContainer->getSegmentationManager()->validateSegmentation(
            $forceOnSegments,
            $context->getVariationTargetingVariables()
        );

        // No Force On match — fall through to normal audience and traffic
        if (!$isForceOnMatched) {
            return null;
        }

        // Force On hit — return a clone so callers cannot mutate campaign state
        $forcedVariation = clone $variation;
        return self::whitelistingResultMap($forcedVariation);
    }

    /**
     * Builds the standard whitelisting result map from a matched variation.
     *
     * @param VariationModel|null $whitelistedVariation Matched variation
     * @return array|null Result map or null when variation is missing
     */
    private static function whitelistingResultMap($whitelistedVariation)
    {
        // Nothing to wrap when no variation was matched
        if (DataTypeUtil::isNull($whitelistedVariation)) {
            return null;
        }

        return [
            'variation' => $whitelistedVariation,
            'variationName' => $whitelistedVariation->getName(),
            'variationId' => $whitelistedVariation->getId(),
        ];
    }

    /**
     * Returns whether the campaign type supports force-user evaluation.
     *
     * @param CampaignModel $campaign Campaign being evaluated
     * @return bool True for testing, rollout, or personalize
     */
    private static function isForceWhitelistingEligible(CampaignModel $campaign)
    {
        $campaignType = $campaign->getType();

        // Testing, rollout, and personalize all support force-user lists
        return $campaignType === CampaignTypeEnum::AB
            || $campaignType === CampaignTypeEnum::ROLLOUT
            || $campaignType === CampaignTypeEnum::PERSONALIZE;
    }

    /**
     * Resolves the user id used when matching force-user lists.
     *
     * @param CampaignModel $campaign Campaign being evaluated
     * @param string $userId Raw user id from context
     * @param string $wingifyUserId Hashed user id
     * @return string User id for variation targeting variables
     */
    private static function forceMatchUserId(CampaignModel $campaign, $userId, $wingifyUserId)
    {
        $campaignType = $campaign->getType();

        // Rollout and personalize always compare against the hashed user id
        if ($campaignType === CampaignTypeEnum::ROLLOUT || $campaignType === CampaignTypeEnum::PERSONALIZE) {
            return $wingifyUserId;
        }

        // Testing uses hashed id only when user lists are enabled on the campaign
        return $campaign->getIsUserListEnabled() ? $wingifyUserId : $userId;
    }

    /**
     * Returns whether the user is on a rollout Force Off list.
     *
     * @param CampaignModel $campaign Rollout campaign
     * @param ContextModel $context User context
     * @param ServiceContainer $serviceContainer Service container
     * @return bool True when the user must be hard-excluded from the rollout
     */
    private static function isUserOnRolloutForceOffList(
        CampaignModel $campaign,
        ContextModel $context,
        ServiceContainer $serviceContainer
    ) {
        // Force Off applies to rollout rules only
        if ($campaign->getType() !== CampaignTypeEnum::ROLLOUT) {
            return false;
        }

        $variations = $campaign->getVariations();
        if (empty($variations)) {
            return false;
        }

        // Force lists live on the first (only) rollout variation
        $rolloutForceSegments = $variations[0]->getWhitelistedSegments();
        if (DataTypeUtil::isNull($rolloutForceSegments) || empty((array) $rolloutForceSegments)) {
            return false;
        }

        // Collect every "not" block — each one is a Force Off user list
        $rolloutForceOffOperands = [];
        self::collectRolloutForceOffNotOperands($rolloutForceSegments, $rolloutForceOffOperands);
        if (empty($rolloutForceOffOperands)) {
            return false;
        }

        // Match the current user against each Force Off list
        $targetingVariables = $context->getVariationTargetingVariables();
        foreach ($rolloutForceOffOperands as $rolloutForceOffOperand) {
            $isForceOffMatched = $serviceContainer->getSegmentationManager()->validateSegmentation(
                $rolloutForceOffOperand,
                $targetingVariables
            );
            if ($isForceOffMatched) {
                return true;
            }
        }

        return false;
    }

    /**
     * Collects every operand nested under a "not" key in rollout force-list DSL.
     *
     * @param mixed $segmentNode Current DSL node
     * @param array $forceOffOperands Accumulator for Force Off operands
     * @return void
     */
    private static function collectRolloutForceOffNotOperands($segmentNode, array &$forceOffOperands)
    {
        // Walk array lists and associative maps the same way
        if (DataTypeUtil::isArray($segmentNode)) {
            foreach ($segmentNode as $operandKey => $operandValue) {
                // Found a Force Off list — keep its inner operand
                if ($operandKey === 'not') {
                    $forceOffOperands[] = $operandValue;
                }
                // Keep searching nested maps/lists for more Force Off blocks
                self::collectRolloutForceOffNotOperands($operandValue, $forceOffOperands);
            }
            return;
        }

        // Walk object-shaped DSL nodes (settings usually decode as objects)
        if (DataTypeUtil::isObject($segmentNode) && !DataTypeUtil::isArray($segmentNode)) {
            foreach (get_object_vars($segmentNode) as $operandKey => $operandValue) {
                // Found a Force Off list — keep its inner operand
                if ($operandKey === 'not') {
                    $forceOffOperands[] = $operandValue;
                }
                // Keep searching nested objects for more Force Off blocks
                self::collectRolloutForceOffNotOperands($operandValue, $forceOffOperands);
            }
        }
    }

    /**
     * Removes Force Off ("not") operands from whitelistedSegments so only Force On clauses remain.
     *
     * Backend encodes Rollout Force Off as a "not" operand around a user-hash list. If those
     * operands are left in place during Force On matching, users who are not on the Force Off
     * list would match via negation and get Force On incorrectly. A list that contains only
     * Force Off must also not count as a whitelist pass.
     *
     * @param mixed $segmentNode Current whitelistedSegments DSL node (object, array, or scalar)
     * @return mixed|null DSL with Force Off ("not") operands removed, or null when empty
     */
    private static function stripForceOffNotOperands($segmentNode)
    {
        // Array path: JSON lists of operands, or associative map-like DSL nodes
        if (DataTypeUtil::isArray($segmentNode)) {
            $isIndexedArray = $segmentNode === []
                || array_keys($segmentNode) === range(0, count($segmentNode) - 1);

            // Indexed list — strip each child and keep only non-empty Force On results
            if ($isIndexedArray) {
                $forceOnOperands = [];
                foreach ($segmentNode as $childSegmentNode) {
                    $forceOnOnlyChild = self::stripForceOffNotOperands($childSegmentNode);
                    if (!DataTypeUtil::isNull($forceOnOnlyChild)) {
                        $forceOnOperands[] = $forceOnOnlyChild;
                    }
                }
                return !empty($forceOnOperands) ? $forceOnOperands : null;
            }

            // Associative map — drop "not" keys and strip nested values
            $forceOnSegmentMap = [];
            foreach ($segmentNode as $operandKey => $operandValue) {
                // Skip Force Off clauses — they are hard-excluded earlier for rollout
                if ($operandKey === 'not') {
                    continue;
                }
                $forceOnOnlyChild = self::stripForceOffNotOperands($operandValue);
                if (!DataTypeUtil::isNull($forceOnOnlyChild)) {
                    $forceOnSegmentMap[$operandKey] = $forceOnOnlyChild;
                }
            }
            return !empty($forceOnSegmentMap) ? $forceOnSegmentMap : null;
        }

        // Object path: settings DSL decoded as stdClass
        if (DataTypeUtil::isObject($segmentNode) && !DataTypeUtil::isArray($segmentNode)) {
            $forceOnSegmentObject = new \stdClass();
            $hasForceOnClauses = false;

            foreach (get_object_vars($segmentNode) as $operandKey => $operandValue) {
                // Skip Force Off clauses — they are hard-excluded earlier for rollout
                if ($operandKey === 'not') {
                    continue;
                }
                $forceOnOnlyChild = self::stripForceOffNotOperands($operandValue);
                if (!DataTypeUtil::isNull($forceOnOnlyChild)) {
                    $forceOnSegmentObject->$operandKey = $forceOnOnlyChild;
                    $hasForceOnClauses = true;
                }
            }

            return $hasForceOnClauses ? $forceOnSegmentObject : null;
        }

        // Scalar leaves (user hashes, operator values) pass through unchanged
        return $segmentNode;
    }

    /**
     * Returns the rule-type label used in force-user log messages.
     *
     * @param CampaignModel $campaign Campaign being evaluated
     * @return string Rule type label
     */
    private static function forceRuleTypeLabel(CampaignModel $campaign)
    {
        // Prefer the human-readable rule type for logs
        if ($campaign->getType() === CampaignTypeEnum::ROLLOUT) {
            return 'rollout';
        }
        if ($campaign->getType() === CampaignTypeEnum::PERSONALIZE) {
            return 'personalize';
        }

        // Testing / AB rules are logged as experiment
        return 'experiment';
    }

    /**
     * Returns the campaign key used in force-user log messages.
     *
     * @param CampaignModel $campaign Campaign being evaluated
     * @return string Campaign key for logs
     */
    private static function forceCampaignKey(CampaignModel $campaign)
    {
        // Testing campaigns already expose a stable key
        if ($campaign->getType() === CampaignTypeEnum::AB) {
            return $campaign->getKey();
        }

        // Rollout / personalize prefer name_ruleKey when both are present
        $campaignName = $campaign->getName() ?? '';
        $ruleKey = $campaign->getRuleKey() ?? '';
        if ($campaignName !== '' && $ruleKey !== '') {
            return $campaignName . '_' . $ruleKey;
        }

        // Fall back to campaign key, then whichever of ruleKey / name is available
        if (!DataTypeUtil::isNull($campaign->getKey())) {
            return $campaign->getKey();
        }

        return $ruleKey !== '' ? $ruleKey : $campaignName;
    }
}
