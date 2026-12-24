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

namespace wingify\Services;

use wingify\Packages\NetworkLayer\Manager\NetworkManager;
use wingify\Utils\ComposerUtil;
use wingify\Utils\NetworkUtil;
use wingify\Packages\Logger\Core\LogManager;
use wingify\Constants\Constants;
use wingify\Enums\HostProfileEnum;
use wingify\Packages\NetworkLayer\Models\RequestModel;
use Exception;
use wingify\Models\Schemas\SettingsSchema;
use wingify\Services\LoggerService;
use wingify\Enums\ApiEnum;
use wingify\Packages\NetworkLayer\Models\ResponseModel;
use wingify\Utils\DebuggerServiceUtil;
use wingify\Models\SettingsModel;
use wingify\Services\ServiceContainer;


interface ISettingsService {
    public function getSettings($forceFetch);
    public function fetchSettings();
}

class SettingsService implements ISettingsService {
    public $sdkKey;
    public $accountId;
    public $expiry;
    public $networkTimeout;
    /** @var string Host for settings / edge API (v2-settings, gateway helper GETs, aliasing) */
    public $hostname = Constants::LEGACY_HOST;
    /** @var string Host for event collection POSTs (/events/t, batch events) */
    public $eventsHostname = Constants::LEGACY_HOST;
    public $hostProfile = HostProfileEnum::WINGIFY;
    /** @var string SDK name sent in network payloads (sn, sd, sdk, etc.) */
    public $sdkName = Constants::SDK_NAME;
    /** @var string SDK version sent in network payloads */
    public $sdkVersion;
    public $port;
    public $protocol = Constants::HTTPS_PROTOCOL;
    public $isGatewayServiceProvided = false;
    private static $instance;
    public $settingsSchemaValidator;
    public $settingsFetchTime;
    public $isSettingsValidOnInit;
    private $networkManager;
    private $logManager;
    public $isProxyUrlProvided = false;
    public $proxyUrl = "";
    public $collectionPrefix;
    public $loggerService;
    public $settings;
    private $serviceContainer;

    /** Associates this SettingsService with its owning SDK instance for multi-instance debug event routing. */
    public function setServiceContainer(ServiceContainer $serviceContainer)
    {
        $this->serviceContainer = $serviceContainer;
    }

    // Applies sampling rules for init, usage-stats, and debug internal events.
    private $internalEventsSamplingService;
    private $processedSettings;

    public function __construct($options, $logManager, $loggerService) {
        $this->logManager = $logManager;
        $this->loggerService = $loggerService;
        $this->internalEventsSamplingService = new InternalEventsSamplingService();
        $this->sdkKey = $options['sdkKey'];
        $this->accountId = $options['accountId'];
        $this->expiry = isset($options['settingsConfig']['expiry']) ? $options['settingsConfig']['expiry'] : Constants::SETTINGS_EXPIRY;
        $this->networkTimeout = isset($options['settingsConfig']['timeout']) ? $options['settingsConfig']['timeout'] : Constants::SETTINGS_TIMEOUT;

        $profile = isset($options['hostProfile']) ? $options['hostProfile'] : HostProfileEnum::WINGIFY;
        $this->hostProfile = $profile;
        $this->applyPlatformHosts($profile);

        $this->sdkName = ComposerUtil::getSdkName();
        $this->sdkVersion = ComposerUtil::getSdkVersion();

        if (isset($options['proxy']['url']) && !empty($options['proxy']['url']) && isset($options['gatewayService']) && !empty($options['gatewayService'])) {
            $this->logManager->info('PROXY_AND_GATEWAY_SERVICE_PROVIDED');
            $this->isGatewayServiceProvided = true;
        }

        if (isset($options['proxy']['url']) && !empty($options['proxy']['url']) && !$this->isGatewayServiceProvided) {
            $this->isProxyUrlProvided = true;
            try {
                $parsedUrl = parse_url($options['proxy']['url']);

                if ($parsedUrl !== false && isset($parsedUrl['host'])) {
                    $this->hostname = $parsedUrl['host'];
                    $this->protocol = isset($parsedUrl['scheme']) ? $parsedUrl['scheme'] : 'https';
                    $this->proxyUrl = $options['proxy']['url'];
                    if (isset($parsedUrl['port'])) {
                        $this->port = intval($parsedUrl['port']);
                    }
                    $this->syncEventsHostToSettingsHost();
                } else {
                    throw new Exception("Invalid proxy url");
                }

            } catch (Exception $e) {
                if (isset($this->logManager) && $this->logManager) {
                    $this->logManager->error('ERROR_PARSING_PROXY_URL', [
                        'err' => $e->getMessage(),
                        'accountId' => strval($this->accountId),
                        'sdkKey' => $this->sdkKey,
                        'an' => 'init'
                    ]);
                }
                $this->applyPlatformHosts($profile);
            }
        }

        if (isset($options['gatewayService']['url'])) {
            $this->isGatewayServiceProvided = true;

            $parsedUrl = parse_url($options['gatewayService']['url']);
            if (!isset($parsedUrl['scheme'])) {
                $parsedUrl = parse_url('https://' . $options['gatewayService']['url']);
            }
            $this->hostname = $parsedUrl['host'];
            $this->protocol = isset($parsedUrl['scheme']) ? $parsedUrl['scheme'] : 'https';
            $this->port = isset($parsedUrl['port']) ? intval($parsedUrl['port']) : null;
            $this->syncEventsHostToSettingsHost();
        }

        $this->settingsSchemaValidator = new SettingsSchema();

        self::$instance = $this;
        $this->logManager->debug('Settings Manager initialized');

        $this->initializeNetworkManager($options);
    }

    /**
     * @param string $profile HostProfileEnum::VWO or HostProfileEnum::WINGIFY
     */
    private function applyPlatformHosts($profile)
    {
        if ($profile === HostProfileEnum::VWO) {
            $this->hostname = Constants::LEGACY_HOST;
            $this->eventsHostname = Constants::LEGACY_HOST;
            return;
        }

        $this->hostname = Constants::EDGE_HOST;
        $this->eventsHostname = Constants::COLLECT_HOST;
    }

    private function syncEventsHostToSettingsHost()
    {
        $this->eventsHostname = $this->hostname;
    }

    public function usesCustomerHostOverride()
    {
        return $this->isGatewayServiceProvided || $this->isProxyUrlProvided;
    }

    public function getSettingsHostname()
    {
        return $this->hostname;
    }

    public function getEventsHostname()
    {
        return $this->eventsHostname;
    }

    public function getHostProfile()
    {
        return $this->hostProfile;
    }

    private function initializeNetworkManager($options) {
        $networkOptions = [
            'isGatewayUrlNotSecure' => isset($options['gatewayService']['isUrlNotSecure'])
                                      ? $options['gatewayService']['isUrlNotSecure']
                                      : false,
            'shouldWaitForTrackingCalls' => isset($options['shouldWaitForTrackingCalls'])
                                      ? $options['shouldWaitForTrackingCalls']
                                      : false,
            'retryConfig' => isset($options['retryConfig']) && is_array($options['retryConfig'])
                                      ? $options['retryConfig']
                                      : null,
            'isProxyUrlNotSecure' => isset($options['proxy']['isUrlNotSecure']) ? $options['proxy']['isUrlNotSecure'] : false,
        ];

        NetworkManager::instance($networkOptions);
    }

    public function setNetworkManager(NetworkManager $networkManager) {
        $this->networkManager = $networkManager;
    }

    public static function instance() {
        return self::$instance;
    }

    public function getSettingsSchemaValidator() {
        return $this->settingsSchemaValidator;
    }

    private function fetchSettingsAndCacheInStorage() {
        try {
            $settings = $this->fetchSettings();
            if ($this->settingsSchemaValidator->isSettingsValid($settings)) {
                $this->isSettingsValidOnInit = true;
                $this->loggerService->info('SETTINGS_FETCH_SUCCESS');
                return $settings;
            } else {
                $this->isSettingsValidOnInit = false;
                $this->loggerService->error('INVALID_SETTINGS_SCHEMA', ['an' => ApiEnum::INIT]);
                return null;
            }
        } catch (Exception $e) {
            $this->isSettingsValidOnInit = false;
            $this->loggerService->error('ERROR_FETCHING_SETTINGS', ['err' => $e->getMessage()], false);
            return null;
        }
    }

    public function fetchSettings() {
        if (!$this->sdkKey || !$this->accountId) {
            throw new Exception('sdkKey is required for fetching account settings. Aborting!');
        }

        $networkInstance = $this->networkManager ? $this->networkManager : NetworkManager::instance();
        $options = (new NetworkUtil())->getSettingsPath($this->sdkKey, $this->accountId);
        $options['platform'] = 'server';
        $options['api-version'] = 1;
        $options['sn'] = $this->sdkName;
        $options['sv'] = $this->sdkVersion;

        if (!$networkInstance->getConfig()->getDevelopmentMode()) {
            $options['s'] = 'prod';
        }

        $settingsFetchStartTime = microtime(true) * 1000;
        $settingsEndpoint = UrlService::getEndpointWithCollectionPrefix(
            Constants::SETTINGS_ENDPOINT,
            $this->isGatewayServiceProvided,
            $this->collectionPrefix
        );

        try {
            $request = new RequestModel(
                $this->getSettingsHostname(),
                'GET',
                $settingsEndpoint,
                $options,
                null,
                null,
                $this->protocol,
                $this->port
            );
            $request->setTimeout($this->networkTimeout);

            $response = $networkInstance->get($request);

            $this->settingsFetchTime = (int)((microtime(true) * 1000) - $settingsFetchStartTime);

            if($response != null) {
                if($response->getTotalAttempts() > 0) {
                    $debugEventProps = NetworkUtil::createNetworkAndRetryDebugEvent($response, null, ApiEnum::INIT, $settingsEndpoint);
                    $debugEventProps["uuid"] = $request->getUuid();

                    // Route settings-fetch retry debug events through this instance's account context.
                    DebuggerServiceUtil::sendDebugEvent($debugEventProps, $this->serviceContainer);
                }
            }
            if($response == null) {
                $response = new ResponseModel();
                $response->setError(new Exception("Network request failed: response is null"));
                $response->setStatusCode($response->getStatusCode());
                $response->setTotalAttempts(0);

                $debugEventProps = NetworkUtil::createNetworkAndRetryDebugEvent(
                    $response,
                    null,
                    ApiEnum::INIT,
                    $settingsEndpoint
                );
                $debugEventProps["uuid"] = $request->getUuid();

                // Route settings-fetch failure debug events through this instance's account context.
                DebuggerServiceUtil::sendDebugEvent($debugEventProps, $this->serviceContainer);
            }

            return $response->getData();

        } catch (Exception $err) {
            if (isset($this->logManager) && $this->logManager) {
                $this->logManager->error('ERROR_FETCHING_SETTINGS', ['err' => $err->getMessage(), 'an' => ApiEnum::INIT], false);
            }
            throw $err;
        }
    }

    public function getSettings($forceFetch = false) {
        if ($forceFetch) {
            return $this->fetchSettingsAndCacheInStorage();
        } else {
            return $this->fetchSettingsAndCacheInStorage();
        }
    }

    /**
     * Returns the parsed settings used for internal event sampling decisions.
     *
     * @return SettingsModel|null Parsed settings from the last successful fetch or update
     */
    public function getProcessedSettings()
    {
        return $this->processedSettings;
    }

    /**
     * Stores the parsed settings for sampling configuration lookups.
     *
     * @param SettingsModel|null $processedSettings Parsed settings from the server
     */
    public function setProcessedSettings($processedSettings)
    {
        $this->processedSettings = $processedSettings;
    }

    /**
     * Returns the service that applies internal SDK event sampling rules.
     *
     * @return InternalEventsSamplingService Internal events sampling service instance
     */
    public function getInternalEventsSamplingService()
    {
        return $this->internalEventsSamplingService;
    }

}
