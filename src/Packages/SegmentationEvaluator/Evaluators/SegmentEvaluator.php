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

namespace wingify\Packages\SegmentationEvaluator\Evaluators;

use wingify\Decorators\StorageDecorator;
use wingify\Models\SettingsModel;
use wingify\Models\User\ContextModel;
use wingify\Models\FeatureModel;
use wingify\Services\StorageService;
use wingify\Packages\SegmentationEvaluator\Enums\SegmentOperatorValueEnum;
use wingify\Packages\SegmentationEvaluator\Evaluators\SegmentOperandEvaluator;
use wingify\Utils\DataTypeUtil;
use wingify\Enums\ApiEnum;

class SegmentEvaluator implements Segmentation
{
    public $settings;
    public $context;
    public $serviceContainer;
    public $feature;
    public $segmentOperandEvaluator;

    public function __construct($serviceContainer = null, $context = null, $feature = null)
    {
        $this->serviceContainer = $serviceContainer;
        $this->context = $context;
        $this->feature = $feature;
        $this->segmentOperandEvaluator = new SegmentOperandEvaluator($serviceContainer);
    }

    public function isSegmentationValid($dsl, $properties, $customAttributes = null, $evaluationContext = null)
    {
        $keyValue = $this->getKeyValue($dsl);
        if ($keyValue === null || !is_array($keyValue) || !isset($keyValue['key']) || !isset($keyValue['value'])) {
            return false;
        }
        $operator = $keyValue['key'];
        $subDsl = $keyValue['value'];
        $storedAttributes = [];
        if ($this->context && is_array($this->context->getCustomAttributes())) {
            $storedAttributes = $this->context->getCustomAttributes();
        }
        $attributes = $customAttributes !== null ? $customAttributes : $storedAttributes;
        $activeContext = $evaluationContext !== null ? $evaluationContext : $this->context;

        switch ($operator) {
            case SegmentOperatorValueEnum::NOT:
                return !$this->isSegmentationValid($subDsl, $properties, $attributes, $activeContext);
            case SegmentOperatorValueEnum::AND:
                return $this->every($subDsl, $properties, $attributes, $activeContext);
            case SegmentOperatorValueEnum::OR:
                return $this->some($subDsl, $properties, $attributes, $activeContext);
            case SegmentOperatorValueEnum::CUSTOM_VARIABLE:
                return $this->segmentOperandEvaluator->evaluateCustomVariableDSL($subDsl, $properties, $this->context);
            case SegmentOperatorValueEnum::CUSTOM_ATTRIBUTE:
                return $this->segmentOperandEvaluator->evaluateCustomVariableDSL($subDsl, $attributes, $activeContext);
            case SegmentOperatorValueEnum::USER:
                return $this->segmentOperandEvaluator->evaluateUserDSL($subDsl, $properties);
            case SegmentOperatorValueEnum::UA:
                return $this->segmentOperandEvaluator->evaluateUserAgentDSL($subDsl, $this->context);
            case SegmentOperatorValueEnum::IP:
                return $this->segmentOperandEvaluator->evaluateStringOperandDSL($subDsl, $this->context, SegmentOperatorValueEnum::IP);
            case SegmentOperatorValueEnum::BROWSER_VERSION:
                return $this->segmentOperandEvaluator->evaluateStringOperandDSL($subDsl, $this->context, SegmentOperatorValueEnum::BROWSER_VERSION);
            case SegmentOperatorValueEnum::OS_VERSION:
                return $this->segmentOperandEvaluator->evaluateStringOperandDSL($subDsl, $this->context, SegmentOperatorValueEnum::OS_VERSION);
            case SegmentOperatorValueEnum::WEB_CAMPAIGN_VARIATION:
                return $this->segmentOperandEvaluator->evaluateCampaignVariationDSL($subDsl, $this->context);
            default:
                return false;
        }
    }

    public function some($dslNodes, $customVariables, $customAttributes = null, $evaluationContext = null)
    {
        $uaParserMap = [];
        $keyCount = 0;
        $isUaParser = false;

        foreach ($dslNodes as $dsl) {
            foreach ($dsl as $key => $value) {
                if (in_array($key, [SegmentOperatorValueEnum::OPERATING_SYSTEM, SegmentOperatorValueEnum::BROWSER_AGENT, SegmentOperatorValueEnum::DEVICE_TYPE, SegmentOperatorValueEnum::DEVICE])) {
                    $isUaParser = true;
                    if (!isset($uaParserMap[$key])) {
                        $uaParserMap[$key] = [];
                    }
                    $valuesArray = is_array($value) ? $value : [$value];
                    foreach ($valuesArray as $val) {
                        if (is_string($val)) {
                            $uaParserMap[$key][] = $val;
                        }
                    }
                    $keyCount++;
                }

                if ($key === SegmentOperatorValueEnum::FEATURE_ID) {
                    $featureIdObject = $dsl->$key;
                    $featureIdArray = get_object_vars($featureIdObject);

                    $featureIdKey = key($featureIdArray);
                    $featureIdValue = $featureIdObject->$featureIdKey;

                    if (in_array($featureIdValue, ['on', 'off'])) {
                        $features = $this->settings->getFeatures();
                        $feature = null;
                        foreach ($features as $f) {
                            if ($f->getId() === (int)$featureIdKey) {
                                $feature = $f;
                                break;
                            }
                        }
                        if ($feature !== null) {
                            $featureKey = $feature->getKey();
                            $result = $this->checkInUserStorage($featureKey, $this->context);
                            if ($featureIdValue === 'off') {
                                return !$result;
                            }
                            return $result;
                        } else {
                            $this->serviceContainer->getLoggerService()->error('FEATURE_NOT_FOUND_WITH_ID', [
                                'featureId' => $feature->getKey(), 
                                'an' => ApiEnum::GET_FLAG,
                                // vwo_sdkDebug visId must be the derived UUID, not the raw userId.
                                'uuid' => $this->context->getUUID(),
                                'sId' => $this->context->getSessionId()
                            ]);
                            return false;
                        }
                    }
                }
            }

            if ($isUaParser && $keyCount === count($dslNodes)) {
                try {
                    $uaParserResult = $this->checkUserAgentParser($uaParserMap);
                    return $uaParserResult;
                } catch (\Exception $err) {
                    $this->serviceContainer->getLoggerService()->error('USER_AGENT_VALIDATION_ERROR', [
                        'error' => $err->getMessage(),
                        'an' => ApiEnum::GET_FLAG,
                        // vwo_sdkDebug visId must be the derived UUID, not the raw userId.
                        'uuid' => $this->context->getUUID(),
                        'sId' => $this->context->getSessionId()
                    ]);
                }
            }

            if ($this->isSegmentationValid($dsl, $customVariables, $customAttributes, $evaluationContext)) {
                return true;
            }
        }
        return false;
    }

    public function every($dslNodes, $customVariables, $customAttributes = null, $evaluationContext = null)
    {
        $locationMap = [];
        foreach ($dslNodes as $dsl) {
            if (isset($dsl->{SegmentOperatorValueEnum::COUNTRY}) || isset($dsl->{SegmentOperatorValueEnum::REGION}) || isset($dsl->{SegmentOperatorValueEnum::CITY})) {
                $this->addLocationValuesToMap($dsl, $locationMap);
                if (count($locationMap) === count($dslNodes)) {
                    return $this->checkLocationPreSegmentation($locationMap);
                }
                continue;
            }
            if (!$this->isSegmentationValid($dsl, $customVariables, $customAttributes, $evaluationContext)) {
                return false;
            }
        }
        return true;
    }

    public function addLocationValuesToMap($dsl, &$locationMap)
    {
        if (isset($dsl->{SegmentOperatorValueEnum::COUNTRY})) {
            $locationMap[SegmentOperatorValueEnum::COUNTRY] = $dsl->{SegmentOperatorValueEnum::COUNTRY};
        }
        if (isset($dsl->{SegmentOperatorValueEnum::REGION})) {
            $locationMap[SegmentOperatorValueEnum::REGION] = $dsl->{SegmentOperatorValueEnum::REGION};
        }
        if (isset($dsl->{SegmentOperatorValueEnum::CITY})) {
            $locationMap[SegmentOperatorValueEnum::CITY] = $dsl->{SegmentOperatorValueEnum::CITY};
        }
    }

    public function checkLocationPreSegmentation($locationMap)
    {
        $ipAddress = $this->context->getIpAddress(); // Use the getter method

        if (empty($ipAddress)) {
            $this->serviceContainer->getLoggerService()->error('INVALID_IP_ADDRESS_IN_CONTEXT_FOR_PRE_SEGMENTATION', ['an' => ApiEnum::GET_FLAG, 'uuid' => $this->context->getUUID(), 'sId' => $this->context->getSessionId()]);
            return false;
        }

        if (empty($this->context->getWingify()) || empty($this->context->getWingify()->getLocation())) {
            return false;
        }

        return $this->valuesMatch($locationMap, $this->context->getWingify()->getLocation());
    }

    public function checkUserAgentParser($uaParserMap)
    {
        $userAgent = $this->context->getUserAgent(); // Use the getter method

        if (empty($userAgent)) {
            $this->serviceContainer->getLoggerService()->error('INVALID_USER_AGENT_IN_CONTEXT_FOR_PRE_SEGMENTATION', ['an' => ApiEnum::GET_FLAG, 'uuid' => $this->context->getUUID(), 'sId' => $this->context->getSessionId()]);
            return false;
        }

        if (empty($this->context->getWingify()) || empty($this->context->getWingify()->getUaInfo())) {
            return false;
        }
        return $this->checkValuePresent($uaParserMap, $this->context->getWingify()->getUaInfo());
    }

    public function checkInUserStorage($featureKey, $context)
    {
        $storageService = new StorageService();
        $storedData = (new StorageDecorator())->getFeatureFromStorage($featureKey, $context, $storageService, $this->serviceContainer);

        return is_array($storedData) && count($storedData) > 0;
    }

    public function checkValuePresent($expectedMap, $actualMap)
    {
        foreach ($actualMap as $key => $value) {
            if (array_key_exists($key, $expectedMap)) {
                $expectedValues = array_map('strtolower', $expectedMap[$key]);
                $actualValue = strtolower($value);

                if ($key === SegmentOperatorValueEnum::DEVICE_TYPE) {
                    $wildcardPatterns = array_filter($expectedValues, function ($val) {
                        return strpos($val, 'wildcard(') === 0 && substr($val, -1) === ')';
                    });

                    if (!empty($wildcardPatterns)) {
                        foreach ($wildcardPatterns as $pattern) {
                            $wildcardPattern = substr($pattern, 9, -1);
                            $regex = '/^' . str_replace('*', '.*', preg_quote($wildcardPattern)) . '$/';
                            if (!preg_match($regex, $actualValue)) {
                                return false;
                            }
                        }
                    }
                } elseif (!in_array($actualValue, $expectedValues)) {
                    return false;
                }
            }
        }
        return true;
    }

    public function valuesMatch($expectedLocationMap, $userLocation)
    {
        foreach ($expectedLocationMap as $key => $value) {
            if (isset($userLocation->$key)) {
                $normalizedValue1 = $this->normalizeValue($value);
                $normalizedValue2 = $this->normalizeValue($userLocation->$key);
                if ($normalizedValue1 !== $normalizedValue2) {
                    return false;
                }
            } else {
                return false;
            }
        }
        return true;
    }

    public function normalizeValue($value)
    {
        if ($value === null || $value === 'undefined') {
            return null;
        }
        return trim($value, '"');
    }

    public static function getKeyValue($dsl)
    {
        if (!is_object($dsl)) {
            return null;
        }

        $dslArray = (array) $dsl;

        if (empty($dslArray)) {
            return null;
        }

        $keys = array_keys($dslArray);
        $key = $keys[0];
        $value = $dslArray[$key];

        return ['key' => $key, 'value' => $value];
    }
}

interface Segmentation
{
    public function isSegmentationValid($dsl, $properties);
}
?>
