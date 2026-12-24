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

use wingify\Utils\FunctionUtil;
use wingify\Utils\UuidUtil;
use wingify\Constants\Constants;
use wingify\Utils\UrlUtil;
use wingify\Enums\UrlEnum;
use wingify\Utils\DataTypeUtil;
use wingify\Packages\NetworkLayer\Manager\NetworkManager;
use wingify\Enums\HeadersEnum;
use wingify\Packages\NetworkLayer\Models\RequestModel;
use Exception;
use wingify\Services\SettingsService;
use wingify\Services\UrlService;
use wingify\Utils\UsageStatsUtil;
use wingify\Enums\EventEnum;
use wingify\Services\LoggerService;
use wingify\Services\ServiceContainer;
use wingify\Enums\DebuggerCategoryEnum;
use wingify\Packages\Logger\Enums\LogLevelEnum;
use wingify\Utils\LogMessageUtil;
use wingify\Enums\ApiEnum;
use wingify\Packages\NetworkLayer\Models\ResponseModel;
use wingify\Utils\DebuggerServiceUtil;
use wingify\Enums\CampaignTypeEnum;

class NetworkUtil {
  private $serviceContainer;

  /**
   * @param ServiceContainer|null $serviceContainer
   */
  public function __construct($serviceContainer = null)
  {
    $this->serviceContainer = $serviceContainer;
  }
  
  /**
   * Gets base properties for bulk operations.
   *
   * @param string $accountId The account identifier
   * @param string $userId The user identifier
   * @return array Array containing session ID and user UUID
   */
  public function getBasePropertiesForBulk($accountId, $userId) {
        $path = [
            'sId' => FunctionUtil::getCurrentUnixTimestamp(),
            'u' => UuidUtil::getUUID($userId, $accountId),
        ];
        return $path;
    }

  /**
   * Constructs the path parameters for settings API requests.
   *
   * @param string $apikey The API key for authentication
   * @param string $accountId The account identifier
   * @return array Array containing API key, random number, and account ID
   */
  public function getSettingsPath($apikey, $accountId) {
        $path = [
            'i' => $apikey,
            'r' => mt_rand(),
            'a' => $accountId,
        ];
        return $path;
    }

    /**
     * Constructs the path parameters for track event API requests.
     *
     * @param string $event The event type
     * @param string $accountId The account identifier
     * @param string $userId The user identifier
     * @return array Array containing event tracking parameters
     */
    public function getTrackEventPath($event, $accountId, $userId)
    {
        $settingsService = $this->resolveSettingsService();
        $path = [
            'event_type' => $event,
            'account_id' => $accountId,
            'uId' => $userId,
            'u' => UuidUtil::getUUID($userId, $accountId),
            'sdk' => $settingsService->sdkName,
            'sdk-v' => $settingsService->sdkVersion,
            'random' => FunctionUtil::getRandomNumber(),
            'ap' => Constants::AP,
            'sId' => FunctionUtil::getCurrentUnixTimestamp(),
            'ed' => json_encode(['p' => 'server']),
        ];

        return $path;
    }

    /**
     * Gets query parameters for event batching API requests.
     *
     * @param string $accountId The account identifier
     * @return array Array containing account ID, SDK name, and SDK version
     */
    public function getEventBatchingQueryParams($accountId)
    {
        $settingsService = $this->serviceContainer->getSettingsService();
        $sdkKey = $settingsService->sdkKey;
        $path = [
            'a' => $accountId,
            'sd' => $settingsService->sdkName,
            'sv' => $settingsService->sdkVersion,
            'env' => $sdkKey
        ];

        return $path;
    }

  /**
   * Constructs base properties for event tracking.
   *
   * @param string $eventName The name of the event
   * @param string $visitorUserAgent The user agent string (optional)
   * @param string $ipAddress The IP address of the visitor (optional)
   * @param bool $isUsageStatsEvent Whether this is a usage stats event (optional)
   * @param int|null $usageStatsAccountId The account ID for usage statistics (optional)
   * @return array Array containing event properties with URL
   */
  public function getEventsBaseProperties($eventName, $visitorUserAgent = '', $ipAddress = '', $isUsageStatsEvent = false, $usageStatsAccountId = null) {
        $settingsService = $this->serviceContainer ? $this->serviceContainer->getSettingsService() : SettingsService::instance();
        $sdkKey = $settingsService->sdkKey;
        $accountId = $settingsService->accountId;

        $properties = [
            'en' => $eventName,
            'a' => $accountId,
            'eTime' => FunctionUtil::getCurrentUnixTimestampInMillis(),
            'random' => FunctionUtil::getRandomNumber(),
            'p' => 'FS',
            'sn'=> $settingsService->sdkName,
            'sv'=> $settingsService->sdkVersion
        ];
        
        if (!empty($visitorUserAgent) && $visitorUserAgent !== null) {
            $properties['visitor_ua'] = $visitorUserAgent;
        }

        if (!empty($ipAddress) && $ipAddress !== null) {
            $properties['visitor_ip'] = $ipAddress;
        }
        $properties['env'] = $sdkKey;
        if ($isUsageStatsEvent) {
            $properties['a'] = $usageStatsAccountId;
        }

        $properties['url'] = Constants::HTTPS_PROTOCOL . $settingsService->getEventsHostname() . UrlService::getEndpointWithCollectionPrefix(
            UrlEnum::EVENTS,
            $settingsService->isGatewayServiceProvided,
            $settingsService->collectionPrefix
        );
        return $properties;
    }

  /**
   * Constructs the base payload structure for events.
   *
   * @param mixed $settings The settings object (can be null)
   * @param string $userId The user identifier
   * @param string $eventName The name of the event
   * @param string $visitorUserAgent The user agent string (optional)
   * @param string $ipAddress The IP address of the visitor (optional)
   * @param bool $isUsageStatsEvent Whether this is a usage stats event (optional)
   * @param int|null $usageStatsAccountId The account ID for usage statistics (optional)
   * @return array Array containing the base event payload structure
   */
  public function getEventBasePayload($settings, $userId, $sessionId, $eventName, $visitorUserAgent = '', $ipAddress = '', $isUsageStatsEvent = false, $usageStatsAccountId = null, $shouldGenerateUuid = true) {
        $settingsService = $this->serviceContainer ? $this->serviceContainer->getSettingsService() : SettingsService::instance();
        $accountId = $isUsageStatsEvent ? $usageStatsAccountId : $settingsService->accountId;
        $uuid = $shouldGenerateUuid ? UuidUtil::getUUID($userId, $accountId) : $userId;
  

        $props = [
            'vwo_sdkName' => $settingsService->sdkName,
            'vwo_sdkVersion' => $settingsService->sdkVersion,
        ];

        if(!$isUsageStatsEvent){
            // set env key for standard sdk events
            $props['vwo_envKey'] = $settingsService->sdkKey;
        }
        $sessionId = $sessionId !== null ? $sessionId : FunctionUtil::getCurrentUnixTimestamp();

        $properties = [
            'd' => [
                'msgId' => "{$uuid}-" . FunctionUtil::getCurrentUnixTimestampInMillis(),
                'visId' => $uuid,
                'sessionId' => $sessionId,
                'event' => [
                    'props' => $props,
                    'name' => $eventName,
                    'time' => FunctionUtil::getCurrentUnixTimestampInMillis(),
                ],
            ],
        ];
        
        if (!$isUsageStatsEvent) {
            // set visitor props for standard sdk events
            $properties['d']['visitor'] = [
                'props' => [
                    'vwo_fs_environment' => $settingsService->sdkKey,
                ],
            ];
        }

        if (!empty($visitorUserAgent) && $visitorUserAgent !== null) {
            $properties['d']['visitor_ua'] = $visitorUserAgent;
        }

        if (!empty($ipAddress) && $ipAddress !== null) {
            $properties['d']['visitor_ip'] = $ipAddress;
        }

        return $properties;
    }

  /**
   * Constructs payload data for tracking user impressions.
   *
   * @param mixed $settings The settings object
   * @param string $eventName The name of the event
   * @param string $campaignId The campaign identifier
   * @param string $variationId The variation identifier
   * @param ContextModel $context The context object
   * @return array Array containing the track user payload data
   */
    public function getTrackUserPayloadData($settings, $eventName, $campaignId, $variationId, $context, $sessionId = 0 ) {
        $userId = $context->getId();
        $visitorUserAgent = $context->getUserAgent();
        $ipAddress = $context->getIpAddress();

        $properties = $this->getEventBasePayload($settings, $userId, $context->getSessionId(), $eventName, $visitorUserAgent, $ipAddress);
        if($sessionId != 0) {
            $properties['d']['sessionId'] = $sessionId;
        }

        // use uuid from context if available
        if ($context->getUUID() !== null) {
            $properties['d']['visId'] = $context->getUUID();
            $properties['d']['msgId'] = "{$context->getUUID()}-" . FunctionUtil::getCurrentUnixTimestampInMillis();
        }
        $properties['d']['event']['props']['id'] = $campaignId;
        $properties['d']['event']['props']['variation'] = $variationId;
        $properties['d']['event']['props']['isFirst'] = 1;

        $this->addPostSegmentationVisitorProps($properties, $context);

        // Add IP address as a standard attribute if available
        if (!empty($ipAddress) && $ipAddress !== null) {
            $properties['d']['visitor']['props']['ip'] = $ipAddress;
        }
        
        // if userAgent is passed, add os_version and browser_version
        if (!empty($visitorUserAgent) && $visitorUserAgent !== null) {
            if (!empty($context->getWingify()) && !empty($context->getWingify()->getUaInfo())) {
                $uaInfo = $context->getWingify()->getUaInfo();
                $properties['d']['visitor']['props']['vwo_osv'] = $uaInfo->os_version;
                $properties['d']['visitor']['props']['vwo_bv'] = $uaInfo->browser_version;
            }
            else {
                $this->serviceContainer->getLoggerService()->error('INVALID_USER_AGENT_FOR_STANDARD_ATTRIBUTES', [
                    'an' => ApiEnum::GET_FLAG,
                    // vwo_sdkDebug visId must be the derived UUID, not the raw userId.
                    'uuid' => $context->getUUID(),
                    'sId' => $context->getSessionId()
                ]);
            }
        }
        
        
        $this->serviceContainer->getLogManager()->debug(
            "IMPRESSION_FOR_TRACK_USER: Impression built for vwo_variationShown event for Account ID:{$settings->getAccountId()}, User ID:{$userId}, and Campaign ID:{$campaignId}"
        );

        return $properties;
    }

  /**
   * Constructs payload data for tracking goal conversions.
   *
   * @param mixed $settings The settings object
   * @param string $userId The user identifier
   * @param string $eventName The name of the event
   * @param array $eventProperties Additional event properties (optional)
   * @param string $visitorUserAgent The user agent string (optional)
   * @param string $ipAddress The IP address of the visitor (optional)
   * @return array Array containing the track goal payload data
   */
  public function getTrackGoalPayloadData($settings, $context, $eventName, $eventProperties) {
        $properties = $this->getEventBasePayload($settings, $context->getId(), $context->getSessionId(), $eventName, $context->getUserAgent(), $context->getIpAddress(), false, null);
        $properties['d']['event']['props']['isCustomEvent'] = true;
        $properties['d']['event']['props']['variation'] = 1;  // temporary value
        $properties['d']['event']['props']['id'] = 1;         // temporary value

        if($context->getSessionId() != 0) {
            $properties['d']['sessionId'] = $context->getSessionId();
        }

        // use uuid from context if available
        if ($context->getUUID() !== null) {
            $properties['d']['visId'] = $context->getUUID();
            $properties['d']['msgId'] = "{$context->getUUID()}-" . FunctionUtil::getCurrentUnixTimestampInMillis();
        }

        if ($eventProperties && DataTypeUtil::isObject($eventProperties) && count($eventProperties) > 0) {
            foreach ($eventProperties as $prop => $value) {
                $properties['d']['event']['props'][$prop] = $value;
            }
        }

        $this->serviceContainer->getLogManager()->debug(
            "IMPRESSION_FOR_TRACK_GOAL: Impression built for {$eventName} event for Account ID:{$settings->getAccountId()}, User ID:{$context->getId()}"
        );

        return $properties;
    }

  /**
   * Constructs payload data for tracking MAU usage.
   *
   * @param mixed $settings The settings object
   * @param ContextModel $context The context object
   * @return array Array containing the track usage payload data
   */
  public function getTrackUsagePayloadData($settings, $context) {
        $properties = $this->getEventBasePayload(
            $settings,
            $context->getId(),
            $context->getSessionId(),
            EventEnum::TRACK_USAGE,
            $context->getUserAgent(),
            $context->getIpAddress(),
            false,
            null
        );

        // Ensure id, variation, and isFirst are unset if they exist
        if (isset($properties['d']['event']['props']['id'])) {
            unset($properties['d']['event']['props']['id']);
        }
        if (isset($properties['d']['event']['props']['variation'])) {
            unset($properties['d']['event']['props']['variation']);
        }
        if (isset($properties['d']['event']['props']['isFirst'])) {
            unset($properties['d']['event']['props']['isFirst']);
        }

        $this->serviceContainer->getLoggerService()->debug('IMPRESSION_FOR_TRACKING_USAGE', [
            'accountId' => $settings->getAccountId(),
            'userId' => $context->getId(),
            'brand' => $this->serviceContainer->getSettingsService()->sdkName
        ]);

        return $properties;
    }

  /**
   * Constructs payload data for setting user attributes.
   *
   * @param mixed $settings The settings object
   * @param string $userId The user identifier
   * @param string $eventName The name of the event
   * @param array $attributes The attributes to set for the user
   * @param string $visitorUserAgent The user agent string (optional)
   * @param string $ipAddress The IP address of the visitor (optional)
   * @return array Array containing the attribute payload data
   */
    public function getAttributePayloadData($settings, $context, $eventName, $attributes) {
        $properties = $this->getEventBasePayload($settings, $context->getId(), $context->getSessionId(), $eventName, $context->getUserAgent(), $context->getIpAddress(), false, null);
  
        $properties['d']['event']['props']['isCustomEvent'] = true;
        $properties['d']['event']['props'][Constants::FS_ENVIRONMENT_EVENT_PROP] = $settings->getSdkKey();
        
        if($context->getSessionId() != 0) {
            $properties['d']['sessionId'] = $context->getSessionId();
        }
        // use uuid from context if available
        if ($context->getUUID() !== null) {
            $properties['d']['visId'] = $context->getUUID();
            $properties['d']['msgId'] = "{$context->getUUID()}-" . FunctionUtil::getCurrentUnixTimestampInMillis();
        }
        // Iterate over the attributes map and append to the visitor properties
        foreach ($attributes as $key => $value) {
            $properties['d']['visitor']['props'][$key] = $value;
        }
    
        $this->serviceContainer->getLogManager()->debug(
            "IMPRESSION_FOR_SYNC_VISITOR_PROP: Impression built for {$eventName} event for Account ID: {$settings->getAccountId()}, User ID: {$context->getId()}"
        );

        return $properties;
    }

  /**
   * Sends a POST API request with the given properties and payload.
   *
   * @param array $properties The query parameters for the request
   * @param array $payload The payload data to send
   * @return mixed The response from the API call or null on failure
   */
  public function sendPostApiRequest($properties, $payload, $userId, $eventProperties = [], $campaignInfo = []) {

        $retryConfig = NetworkManager::Instance()->getRetryConfig();
        $headers = [];

        $userAgent = isset($payload['d']['visitor_ua']) ? $payload['d']['visitor_ua'] : null;
        $ipAddress = isset($payload['d']['visitor_ip']) ? $payload['d']['visitor_ip'] : null;

        // Set headers
        if ($userAgent) {
            $headers[HeadersEnum::USER_AGENT] = $userAgent;
        }
        if ($ipAddress) {
            $headers[HeadersEnum::IP] = $ipAddress;
        }

        $settingsService = $this->serviceContainer ? $this->serviceContainer->getSettingsService() : SettingsService::instance();
        $networkManager = $this->serviceContainer ? $this->serviceContainer->getNetworkManager() : NetworkManager::instance();
        $logManager = $this->serviceContainer->getLogManager();
        $isGatewayServiceProvided = $settingsService->isGatewayServiceProvided;

        $request = new RequestModel(
            $settingsService->getEventsHostname(),
            'POST',
            UrlService::getEndpointWithCollectionPrefix(UrlEnum::EVENTS, $isGatewayServiceProvided, $settingsService->collectionPrefix),
            $properties,
            $payload,
            $headers,
            $settingsService->protocol,
            $settingsService->port,
            $retryConfig
        );

        $request->setEventName($properties['en']);
        $request->setUuid($payload['d']['visId']);

        $apiName = null;
        $extraDataForMessage = null;

        if ($properties['en'] === EventEnum::VARIATION_SHOWN) {
            $apiName = ApiEnum::GET_FLAG;

            if (
                isset($campaignInfo['campaignType']) &&
                (
                    $campaignInfo['campaignType'] === CampaignTypeEnum::ROLLOUT ||
                    $campaignInfo['campaignType'] === CampaignTypeEnum::PERSONALIZE
                )
            ) {
                $extraDataForMessage =
                    'feature: ' . ($campaignInfo['featureKey'] ?? null) .
                    ', rule: ' . ($campaignInfo['variationName'] ?? null);
            } else {
                $extraDataForMessage =
                    'feature: ' . ($campaignInfo['featureKey'] ?? null) .
                    ', rule: ' . ($campaignInfo['campaignKey'] ?? null) .
                    ' and variation: ' . ($campaignInfo['variationName'] ?? null);
            }

            // Set campaignId if present in payload
            if (
                isset($payload['d']['event']['props']['id']) &&
                is_numeric($payload['d']['event']['props']['id'])
            ) {
                $request->setCampaignId((string) $payload['d']['event']['props']['id']);
            }

        } else if ($properties['en'] === EventEnum::SYNC_VISITOR_PROP) {

            $apiName = ApiEnum::SET_ATTRIBUTE;
            $extraDataForMessage = $apiName;

        } else if (
            $properties['en'] !== EventEnum::DEBUGGER_EVENT &&
            $properties['en'] !== EventEnum::SDK_INIT
        ) {

            $apiName = ApiEnum::TRACK_EVENT;
            $extraDataForMessage = 'event: ' . ($properties['en'] ?? '');

            if (!empty($eventProperties)) {
                $request->setEventProperties($eventProperties);
            }
        }

        try {
            // Ensure NetworkManager has client attached if using singleton fallback
            if (!$this->serviceContainer && $networkManager) {
                $networkOptions = [
                    'isGatewayUrlNotSecure' => false,
                    'isProxyUrlNotSecure' => false
                ];
                $networkManager->attachClient(null, $networkOptions);
            }
            
            $response = $networkManager->post($request);
            
            if ($response->getStatusCode() !== 0 && $response->getTotalAttempts() > 0) {
                $debugEventProps = NetworkUtil::createNetworkAndRetryDebugEvent($response, $payload, $apiName, $extraDataForMessage);
                $debugEventProps["uuid"] = $request->getUuid();

                // Route retry debug events through the originating instance's account context.
                DebuggerServiceUtil::sendDebugEvent($debugEventProps, $this->serviceContainer);
                $this->serviceContainer->getLoggerService()->info("NETWORK_CALL_SUCCESS_WITH_RETRIES", [
                    "extraData" => "POST " . UrlService::getEndpointWithCollectionPrefix(UrlEnum::EVENTS, $isGatewayServiceProvided, $settingsService->collectionPrefix),
                    "attempts" => $response->getTotalAttempts(),
                    "err" => $response->getError()
                ]);
            }
            
            // Fire-and-forget (socket-based) case:
            //No HTTP response was received (statusCode is null) because we didn't wait for one.
            //In this case, treat the call as a success, not a failure.
            //If the response is null or the status code is null, then the call was successful.
            $accountId = $this->serviceContainer->getSettingsService()->accountId;
            $uuid = $request->getUuid();
            if($response->getStatusCode() == 0 && $response->getTotalAttempts() == 0) {
                $this->serviceContainer->getLoggerService()->info("NETWORK_CALL_SUCCESS", [
                    'event' => $properties['en'],
                    'endPoint' => UrlService::getEndpointWithCollectionPrefix(UrlEnum::EVENTS, $isGatewayServiceProvided, $settingsService->collectionPrefix),
                    'accountId' => $accountId,
                    'userId' => $userId,
                    'uuid' => $uuid
                ]);
            }

            // Log error if status code is not 2xx (regardless of retries)
            if(($response->getStatusCode() < Constants::HTTP_SUCCESS_MIN || $response->getStatusCode() > Constants::HTTP_SUCCESS_MAX) && $response->getTotalAttempts() > 0) {
                $responseModel = new ResponseModel();
                $responseModel->setError(new Exception("Network request failed: response is null"));
                $responseModel->setStatusCode($response->getStatusCode());
                
                $debugEventProps = NetworkUtil::createNetworkAndRetryDebugEvent($responseModel, $payload, $apiName, $extraDataForMessage);
                $debugEventProps["uuid"] = $request->getUuid();

                // Route retry debug events through the originating instance's account context.
                DebuggerServiceUtil::sendDebugEvent($debugEventProps, $this->serviceContainer);

                $this->serviceContainer->getLoggerService()->error("NETWORK_CALL_FAILED", [
                    'method' => 'POST',
                    'err' => $response->getError()
                ], false);
            }
        } catch (Exception $err) {
            $this->serviceContainer->getLoggerService()->error("NETWORK_CALL_FAILED", [
                'method' => 'POST',
                'err' => $err->getMessage()
            ], false);
        }
    }

  /**
   * Sends a GET API request with the given properties and endpoint.
   *
   * @param array $properties The query parameters for the request
   * @param string $endpoint The API endpoint to call
   * @return mixed The response from the API call or null on failure
   */
  public function sendGetApiRequest($properties, $endpoint) {
        $settingsService = $this->serviceContainer ? $this->serviceContainer->getSettingsService() : SettingsService::instance();
        $networkManager = $this->serviceContainer ? $this->serviceContainer->getNetworkManager() : NetworkManager::instance();
        $loggerService = $this->serviceContainer->getLoggerService();
        
        $request = new RequestModel(
            $settingsService->hostname,
            'Get',
            UrlService::getEndpointWithCollectionPrefix($endpoint, $settingsService->isGatewayServiceProvided, $settingsService->collectionPrefix),
            $properties,
            null,
            null,
            $settingsService->protocol,
            $settingsService->port
        );
        try {
            // Ensure NetworkManager has client attached if using singleton fallback
            if (!$this->serviceContainer && $networkManager) {
                $networkOptions = [
                    'isGatewayUrlNotSecure' => false,
                    'isProxyUrlNotSecure' => false
                ];
                // Ensure singleton has client attached
                $networkManager->attachClient(null, $networkOptions);
            }
            
            $response = $networkManager->get($request);
            return $response; // Return the response model
        } catch (Exception $err) {
            $errorMessage = $err instanceof \Exception ? $err->getMessage() : 'Unknown error';
            $loggerService->error("Error occurred while sending GET request: $errorMessage");
            return null;
        }
    }
   

    /**
     * Sends an event to the FME server.
     *
     * @param array $properties The properties of the event
     * @param array $payload The payload of the event
     * @param string $eventName The name of the event
     * @return array|false The response data if successful, false otherwise
     */
    public function sendEvent($properties, $payload, $eventName) {
        // Use the instance NetworkManager so debug/error events respect per-instance retry and routing config.
        $networkManager = $this->serviceContainer ? $this->serviceContainer->getNetworkManager() : NetworkManager::instance();
        $retryConfig = $networkManager->getRetryConfig();

        if($eventName == EventEnum::ERROR){
            $retryConfig['shouldRetry'] = false;
        }
        $settingsService = $this->serviceContainer ? $this->serviceContainer->getSettingsService() : SettingsService::instance();
        $baseUrl = $settingsService->getEventsHostname();
        $protocol = $settingsService->protocol ?? Constants::HTTPS_PROTOCOL;
        $port = $settingsService->port ?? null;
        $isGatewayServiceProvided = $settingsService->isGatewayServiceProvided;
        try {
            $request = new RequestModel(
                $baseUrl,
                'POST',
                UrlService::getEndpointWithCollectionPrefix(UrlEnum::EVENTS, $isGatewayServiceProvided, $settingsService->collectionPrefix),
                $properties,
                $payload,
                null,
                $protocol,
                $port,
                $retryConfig
            );
    
            // Perform the network POST request synchronously
            $networkManager = $this->serviceContainer ? $this->serviceContainer->getNetworkManager() : NetworkManager::instance();
            // Ensure NetworkManager has client attached if using singleton fallback
            if (!$this->serviceContainer && $networkManager) {
                $networkOptions = [
                    'isGatewayUrlNotSecure' => false,
                    'isProxyUrlNotSecure' => false
                ];
                // Ensure singleton has client attached
                $networkManager->attachClient(null, $networkOptions);
            }
            $response = $networkManager->post($request);
            return $response;
        } catch (Exception $e) {
            $this->serviceContainer->getLoggerService()->error('NETWORK_CALL_FAILED', [
                'method' => 'POST', 'error' => $e->getMessage()
            ]);
            return false;
        }
    }
    
    /**
     * Constructs the payload for SDK init called event.
     *
     * @param string $eventName The name of the event
     * @return array The constructed payload with required fields
     */
    public function getSdkInitEventPayload($eventName)
    {
        $settingsService = $this->serviceContainer ? $this->serviceContainer->getSettingsService() : SettingsService::instance();
        $userId = $settingsService->accountId . '_' . $settingsService->sdkKey;
        $properties = $this->getEventBasePayload(null, $userId, FunctionUtil::getCurrentUnixTimestamp(), $eventName, null, null);

        // Set the required fields as specified
        $properties['d']['event']['props'][Constants::FS_ENVIRONMENT_EVENT_PROP] = $settingsService->sdkKey;
        $properties['d']['event']['props'][Constants::PRODUCT] = Constants::FME;
        $properties['d']['event']['props']['data'] = [
            'isSDKInitialized' => true,
        ];

        return $properties;
    }

    /**
     * Constructs the payload for SDK usage stats event.
     *
     * @param string $eventName The name of the event.
     * @param int $usageStatsAccountId The account ID for usage statistics.
     * @param int|null $settingsFetchTime Time taken to fetch settings in milliseconds.
     * @param int|null $sdkInitTime Time taken to initialize the SDK in milliseconds.
     * @param array|null $initOptions SDK initialization options included as initConfig.
     * @return array The constructed payload with required fields.
     */
    public function getSDKUsageStatsEventPayload(
        $eventName,
        $usageStatsAccountId,
        $settingsFetchTime = null,
        $sdkInitTime = null,
        $initOptions = null
    ) {
        // Build userId as accountId_sdkKey (not usageStatsAccountId_sdkKey)
        $settingsService = $this->serviceContainer ? $this->serviceContainer->getSettingsService() : SettingsService::instance();
        $userId = $settingsService->accountId . '_' . $settingsService->sdkKey;

        // Pass $usageStatsAccountId as the last argument (6th) to getEventBasePayload, with $isUsageStatsEvent = true
        $properties = $this->getEventBasePayload(
            null,
            $userId,
            FunctionUtil::getCurrentUnixTimestamp(),
            $eventName,
            null,
            null,
            true,
            $usageStatsAccountId
        );

        // Set the required fields as specified
        $properties['d']['event']['props'][Constants::PRODUCT] = Constants::FME;
        $properties['d']['event']['props']['vwoMeta'] = UsageStatsUtil::getInstance()->getUsageStats();

        // Only include non-null observability fields.
        $data = [];
        if ($settingsFetchTime !== null) {
            $data['settingsFetchTime'] = $settingsFetchTime;
        }
        if ($sdkInitTime !== null) {
            $data['sdkInitTime'] = $sdkInitTime;
        }
        $initConfig = self::buildInitConfig($initOptions);
        if ($initConfig !== null) {
            $data['initConfig'] = $initConfig;
        }

        if (!empty($data)) {
            $properties['d']['event']['props']['data'] = $data;
        }
        return $properties;
    }

    /**
     * Builds a JSON-serializable map of SDK init options.
     * Excludes non-serializable runtime dependencies.
     * Only non-null fields are added.
     *
     * @param array|null $options The SDK initialization options to convert into initConfig.
     * @return array|null A plain map of serializable init option values, or null if options is null.
     */
    private static function buildInitConfig($options)
    {
        if ($options === null || !is_array($options)) {
            return null;
        }

        $initConfig = [];

        // Plain/serializable init fields — set only when present
        $optionalFields = [
            'sdkKey' => $options['sdkKey'] ?? null,
            'accountId' => $options['accountId'] ?? null,
            'logger' => $options['logger'] ?? null,
            'pollInterval' => $options['pollInterval'] ?? null,
            'gatewayService' => $options['gatewayService'] ?? null,
            'isUsageStatsDisabled' => $options['isUsageStatsDisabled'] ?? null,
            '_vwo_meta' => $options['_vwo_meta'] ?? null,
            'isAliasingEnabled' => $options['isAliasingEnabled'] ?? null,
            'proxyUrl' => isset($options['proxy']['url']) ? $options['proxy']['url'] : null,
            'shouldWaitForTrackingCalls' => $options['shouldWaitForTrackingCalls'] ?? null,
            'isDevelopmentMode' => $options['isDevelopmentMode'] ?? null,
            'hostProfile' => $options['hostProfile'] ?? null,
        ];
        foreach ($optionalFields as $key => $value) {
            if ($value !== null) {
                $initConfig[$key] = $value;
            }
        }

        // Runtime deps are not JSON-safe; record presence only
        $initConfig['integrations'] = isset($options['integrations']);
        $initConfig['networkClientInterface'] = isset($options['network']['client']);
        $initConfig['segmentEvaluator'] = isset($options['segmentation']);
        $initConfig['storage'] = isset($options['storage']);
        $initConfig['settings'] = isset($options['settings']) && !empty($options['settings']);

        // Flatten retry config when provided
        if (isset($options['retryConfig']) && is_array($options['retryConfig'])) {
            $initConfig['retryConfig'] = $options['retryConfig'];
        }

        // Flatten batch config; flush callback is presence-only
        if (isset($options['batchEvents']) && is_array($options['batchEvents'])) {
            $batchEvents = $options['batchEvents'];
            $batchConfig = [];
            if (isset($batchEvents['eventsPerRequest'])) {
                $batchConfig['eventsPerRequest'] = $batchEvents['eventsPerRequest'];
            }
            if (isset($batchEvents['requestTimeInterval'])) {
                $batchConfig['requestTimeInterval'] = $batchEvents['requestTimeInterval'];
            }
            $batchConfig['flushCallback'] = isset($batchEvents['flushCallback']) && is_callable($batchEvents['flushCallback']);
            $initConfig['batchEventData'] = $batchConfig;
        }

        return $initConfig;
    }

    /**
     * Creates network and retry debug event properties
     *
     * @param ResponseModel $response The response model
     * @param array $payload The payload data
     * @param string $apiName The API name
     * @param string $extraData Extra data for the message
     * @return array Debug event properties
     */
    public static function createNetworkAndRetryDebugEvent($response, $payload, $apiName, $extraData) {
        try {
            // Set category, if call got success then category is retry, otherwise network
            $category = DebuggerCategoryEnum::RETRY;
            $msg_t = Constants::NETWORK_CALL_SUCCESS_WITH_RETRIES;
            $lt = LogLevelEnum::INFO;

            $msgTemplate = LoggerService::$infoMessages['NETWORK_CALL_SUCCESS_WITH_RETRIES'] ?? 'NETWORK_CALL_SUCCESS_WITH_RETRIES';

            if ($response->getStatusCode() !== Constants::HTTP_SUCCESS_MIN) {
                $category = DebuggerCategoryEnum::NETWORK;
                $msg_t = Constants::NETWORK_CALL_FAILURE_AFTER_MAX_RETRIES;

                $msgTemplate = LoggerService::$errorMessages['NETWORK_CALL_FAILURE_AFTER_MAX_RETRIES'] ?? 'NETWORK_CALL_FAILURE_AFTER_MAX_RETRIES';
                $lt = LogLevelEnum::ERROR;
            }

            $msg = LogMessageUtil::buildMessage(
                $msgTemplate,
                [
                    'extraData' => $extraData,
                    'attempts' => method_exists($response, 'getTotalAttempts') ? $response->getTotalAttempts() : -1,
                    'err' => $response->getError()->getMessage()
                ]
            );

            $debugEventProps = [
                'cg' => $category,
                'msg_t' => $msg_t,
                'msg' => $msg,
                'lt' => $lt
            ];

            if ($apiName) {
                $debugEventProps['an'] = $apiName;
            }

            // Extract sessionId from payload.d.sessionId
            if (isset($payload['d']['sessionId'])) {
                $debugEventProps['sId'] = $payload['d']['sessionId'];
            } else {
                $debugEventProps['sId'] = FunctionUtil::getCurrentUnixTimestamp();
            }

            return $debugEventProps;

        } catch (Exception $err) {
            return [
                'cg' => DebuggerCategoryEnum::NETWORK,
                'an' => $apiName,
                'msg_t' => 'NETWORK_CALL_FAILED',
                'msg' => LogMessageUtil::buildMessage(
                    LoggerService::$errorMessages['NETWORK_CALL_FAILED'] ?? 'NETWORK_CALL_FAILED',
                    [
                        'method' => $extraData,
                        'err' => $err->getMessage()
                    ]
                ),
                'lt' => LogLevelEnum::ERROR,
                'sId' => FunctionUtil::getCurrentUnixTimestamp()
            ];
        }
    }

    /**
     * Constructs the payload for debugger event.
     * Uses the instance-bound SettingsService (via ServiceContainer) instead of the static singleton.
     *
     * @param array $eventProps The properties for the event
     * @return array The constructed payload
     */
    public function getDebuggerEventPayload($eventProps = []) {
        $settingsService = $this->resolveSettingsService();
        $accountId = $settingsService->accountId;
        $sdkKey = $settingsService->sdkKey;
        
        if (!isset($eventProps['uuid'])) {
            $uuid = UuidUtil::getUUID($accountId . '_' . $sdkKey, $accountId);
            $eventProps['uuid'] = $uuid;
        } else {
            $uuid = $eventProps['uuid'];
        }

        $properties = $this->getEventBasePayload(
            null,
            $uuid,
            FunctionUtil::getCurrentUnixTimestamp(),
            EventEnum::DEBUGGER_EVENT,
            null,
            null,
            false,
            null,
            false
        );

        $properties['d']['event']['props'] = [];
        
        // add session id to the event props if not present
        if (isset($eventProps['sId'])) {
            $properties['d']['sessionId'] = $eventProps['sId'];
        } else {
            $eventProps['sId'] = $properties['d']['sessionId'];
        }
        
        $properties['d']['event']['props']['vwoMeta'] = array_merge($eventProps, [
            'a' => $accountId,
            'product' => Constants::FME,
            'sn' => $settingsService->sdkName,
            'sv' => $settingsService->sdkVersion,
            'eventId' => UuidUtil::getRandomUUID($sdkKey),
        ]);

        return $properties;
    }


    /**
     * Creates payload for holdout variation shown event.
     * Similar to getTrackUserPayloadData but specifically for holdouts.
     * @param ServiceContainer $serviceContainer The service container.
     * @param string $eventName The event name.
     * @param int $holdoutId The holdout ID (used as campaignId).
     * @param int $variationId The variation ID (1 if IN holdout, 2 if NOT IN holdout).
     * @param ContextModel $context The user context model containing user-specific data.
     * @param int $featureId The feature ID.
     * @return array The holdout payload data.
     */
    public function createHoldoutPayload(
        ServiceContainer $serviceContainer,
        $eventName,
        $holdoutId,
        $variationId,
        $context,
        $featureId
    ) {   

        $userId = $context->getId();
        $properties = $this->getEventBasePayload(
            $serviceContainer->getSettingsService(),
            $userId,
            $context->getSessionId(),
            $eventName,
            $context->getUserAgent(),
            $context->getIpAddress()
        );

        $properties['d']['event']['props']['id'] = $holdoutId;
        $properties['d']['event']['props']['variation'] = $variationId;
        $properties['d']['event']['props']['isFirst'] = 1;
        $properties['d']['event']['props']['fId'] = $featureId;

        $this->addPostSegmentationVisitorProps($properties, $context);

        return $properties;
    }

    /**
     * Copies post-segmentation keys onto visitor props.
     * Custom variables win when the same key exists in custom attributes.
     *
     * @param array $properties Event payload whose visitor props will be updated.
     * @param mixed $context User context that holds custom variables, custom attributes, and post-segmentation keys.
     * @return void
     */
    private function addPostSegmentationVisitorProps(&$properties, $context)
    {
        $postSegmentationVariables = $context->getPostSegmentationVariables();
        if (!is_array($postSegmentationVariables) || empty($postSegmentationVariables)) {
            return;
        }
        if (!isset($properties['d']['visitor']['props']) || !is_array($properties['d']['visitor']['props'])) {
            return;
        }

        $customVariables = $context->getCustomVariables();
        $customAttributes = $context->getCustomAttributes();
        if (!is_array($customAttributes)) {
            $customAttributes = [];
        }

        foreach ($postSegmentationVariables as $key) {
            if (is_array($customVariables) && array_key_exists($key, $customVariables)) {
                $properties['d']['visitor']['props'][$key] = $customVariables[$key];
            } elseif (array_key_exists($key, $customAttributes)) {
                $properties['d']['visitor']['props'][$key] = $customAttributes[$key];
            }
        }
    }

    /**
     * @return SettingsService
     */
    private function resolveSettingsService()
    {
        if ($this->serviceContainer) {
            return $this->serviceContainer->getSettingsService();
        }

        return SettingsService::instance();
    }

}

?>