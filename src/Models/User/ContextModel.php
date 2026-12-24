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

namespace wingify\Models\User;

use wingify\Services\SettingsService;
use wingify\Utils\UuidUtil;
use wingify\Utils\FunctionUtil;

class ContextModel
{
    private $id;
    private $userAgent;
    private $ipAddress;
    private $customVariables = [];
    private $customAttributes = [];
    private $variationTargetingVariables = [];
    private $_wingify;
    private $postSegmentationVariables = [];
    private $uuid;
    private $sessionId;
    private $bucketingSeed;
    private $platformVariables;

    public function modelFromDictionary($context)
    {
        $this->id = isset($context['id']) ? $context['id'] : null;
        $this->userAgent = isset($context['userAgent']) ? $context['userAgent'] : null;
        $this->ipAddress = isset($context['ipAddress']) ? $context['ipAddress'] : null;
        $this->bucketingSeed = isset($context['bucketingSeed']) ? $context['bucketingSeed'] : null;

        if (isset($context['platformVariables'])) {
            $this->platformVariables = $context['platformVariables'];
        }

        if (isset($context['customVariables'])) {
            $this->customVariables = $context['customVariables'];
        }

        if (isset($context['customAttributes'])) {
            $this->customAttributes = $context['customAttributes'];
        }

        if (isset($context['variationTargetingVariables'])) {
            $this->variationTargetingVariables = $context['variationTargetingVariables'];
        }

        if (isset($context['_wingify'])) {
            $this->_wingify = $context['_wingify'];
        }

        if (isset($context['postSegmentationVariables'])) {
            $this->postSegmentationVariables = $context['postSegmentationVariables'];
        }

        if (isset($context['sessionId'])) {
            $this->sessionId = $context['sessionId'];
        }

        // set uuid in context if available, otherwise generate a new one
        if (isset($context['uuid'])) {
            $this->uuid = $context['uuid'];
        } else {
            $this->uuid = UuidUtil::getUUID($this->id, SettingsService::instance()->accountId);
        }

        return $this;
    }

    public function getId()
    {
        return $this->id;
    }

    public function getUserAgent()
    {
        return $this->userAgent;
    }

    public function getIpAddress()
    {
        return $this->ipAddress;
    }

    public function getCustomVariables()
    {
        return $this->customVariables;
    }

    public function getCustomAttributes()
    {
        return $this->customAttributes;
    }

    public function getVariationTargetingVariables()
    {
        return $this->variationTargetingVariables;
    }

    public function getWingify()
    {
        return $this->_wingify;
    }

    public function setCustomVariables($customVariables)
    {
        $this->customVariables = $customVariables;
    }

    public function setCustomAttributes($customAttributes)
    {
        $this->customAttributes = $customAttributes;
    }

    /**
     * Add every custom attribute key to the context's post-segmentation variables.
     *
     * @param ContextModel $context
     * @return void
     */
    public static function attachCustomAttributesForPostSegmentation($context)
    {
        if ($context === null) {
            return;
        }

        $customAttributes = $context->getCustomAttributes();
        if (!is_array($customAttributes) || empty($customAttributes)) {
            return;
        }

        $existing = $context->getPostSegmentationVariables();
        if (!is_array($existing)) {
            $existing = [];
        }

        foreach (array_keys($customAttributes) as $key) {
            if (!in_array($key, $existing, true)) {
                $existing[] = $key;
            }
        }

        $context->setPostSegmentationVariables($existing);
    }

    public function setVariationTargetingVariables($variationTargetingVariables)
    {
        $this->variationTargetingVariables = $variationTargetingVariables;
    }

    public function setWingify($wingify)
    {
        $this->_wingify = $wingify;
    }

    public function getPostSegmentationVariables()
    {
        return $this->postSegmentationVariables;
    }

    public function setPostSegmentationVariables($postSegmentationVariables)
    {
        $this->postSegmentationVariables = $postSegmentationVariables;
    }

    public function getSessionId()
    {
        return $this->sessionId;
    }

    public function setSessionId($sessionId)
    {
        $this->sessionId = $sessionId;
    }

    public function getUUID()
    {
        return $this->uuid;
    }

    public function getBucketingSeed()
    {
        return $this->bucketingSeed;
    }

    public function getPlatformVariables()
    {
        return $this->platformVariables;
    }

    public function setPlatformVariables($platformVariables)
    {
        $this->platformVariables = $platformVariables;
    }
}

?>
