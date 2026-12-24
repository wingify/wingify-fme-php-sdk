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

namespace wingify\Packages\SegmentationEvaluator\Core;

use wingify\Packages\SegmentationEvaluator\Evaluators\SegmentEvaluator;
use wingify\Models\SettingsModel;
use wingify\Enums\UrlEnum;
use wingify\Utils\GatewayServiceUtil;
use wingify\Services\LoggerService;
use wingify\Packages\Logger\Enums\LogLevelEnum;
use wingify\Models\User\ContextModel;
use wingify\Models\FeatureModel;
use wingify\Models\User\ContextMetaModel;
use wingify\Services\UrlService;
use wingify\Services\ServiceContainer;
use wingify\Enums\ApiEnum;

class SegmentationManager {
    private $evaluator;

    public function __construct() {
        $this->evaluator = new SegmentEvaluator();
    }

    /**
     * Attaches an evaluator to the manager, or creates a new one if none is provided.
     * @param SegmentEvaluator|null $evaluator Optional evaluator to attach.
     */
    public function attachEvaluator($evaluator = null) {
        $this->evaluator = $evaluator ?? new SegmentEvaluator();
    }

    /**
     * Sets the contextual data for the segmentation process.
     * @param ServiceContainer $serviceContainer The service container.
     * @param FeatureModel $feature The feature data including segmentation needs.
     * @param ContextModel $context The context data for the evaluation.
     */
    public function setContextualData(ServiceContainer $serviceContainer, $feature, $context) {
        $settings = $serviceContainer->getSettings();
        $loggerService = $serviceContainer->getLoggerService();
        
        // Pass serviceContainer into SegmentEvaluator so SegmentOperandEvaluator is also wired.
        // Previously only $this->evaluator->serviceContainer was set, leaving
        // segmentOperandEvaluator->serviceContainer null and causing
        // "Call to a member function getLogManager() on null" during holdout/IP/UA segmentation.
        $this->attachEvaluator(new SegmentEvaluator($serviceContainer, $context, $feature));
        $this->evaluator->settings = $settings; // Set settings in evaluator

        // if both user agent and ip is null then we should not get data from gateway service
        if ($context->getUserAgent() === null && $context->getIpAddress() === null) {
            return;
        }

        // Check if any holdout requires gateway service
        $holdouts = $settings->getHoldouts();
        if (!is_array($holdouts)) {
            $holdouts = [];
        }
        $isGatewayServiceRequiredForHoldouts = !empty(array_filter($holdouts, function ($holdout) {
            return is_object($holdout) && $holdout->getIsGatewayServiceRequired();
        }));
       
        if ((
            $feature->getIsGatewayServiceRequired() && 
            $serviceContainer->getSettingsService()->isGatewayServiceProvided && 
            $context->getWingify() === null
        ) || $isGatewayServiceRequiredForHoldouts) {
            // if both user agent and ip address are not available, return
            if ($context->getUserAgent() === null && $context->getIpAddress() === null) {
                return;
            }

            $queryParams = [];
            if ($context->getUserAgent()) {
                $queryParams['userAgent'] = $context->getUserAgent();
            }

            if ($context->getIpAddress()) {
                $queryParams['ipAddress'] = $context->getIpAddress();
            }
            try {
                $params = GatewayServiceUtil::getQueryParams($queryParams);
                $gatewayData = GatewayServiceUtil::getFromGatewayService($serviceContainer, $params, UrlEnum::GET_USER_DATA, $context);
                $context->setWingify((new ContextMetaModel())->modelFromDictionary($gatewayData));
            } catch (\Exception $err) {
                $loggerService->error('ERROR_SETTING_SEGMENTATION_CONTEXT', ['err' => $err->getMessage(), 'an' => ApiEnum::GET_FLAG, 'uuid' => $context->getUUID(), 'sId' => $context->getSessionId()]);
            }
        }
    }

    /**
     * Validates the segmentation against provided DSL and properties.
     * @param array $dsl The segmentation DSL.
     * @param array $properties The properties to validate against.
     * @param ContextModel|null $context Optional context for this evaluation.
     * @returns bool True if segmentation is valid, otherwise false.
     */
    public function validateSegmentation($dsl, $properties, $context = null) {
        if ($context) {
            $this->evaluator->context = $context;
        }

        $customAttributes = null;
        if ($context) {
            $customAttributes = $context->getCustomAttributes();
            if (!is_array($customAttributes)) {
                $customAttributes = [];
            }
        }

        return $this->evaluator->isSegmentationValid($dsl, $properties, $customAttributes, $context);
    }
}

?>
