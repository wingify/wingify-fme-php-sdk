# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [2.30.0] - 2026-12-24

### Added

- Added `customAttributes` on the user context. Campaign, feature, and holdout segments can target them with the `custom_attribute` operator, using the same operators as custom variables. When pre-segmentation passes, the campaign has no segment, or the user is forced to a variation, every custom attribute is included on the variation-shown event. Holdout impressions include every custom attribute for both in holdout and not in holdout. Impact analysis impressions include every custom attribute for both Flag On and Flag Off. If the same key is also in `customVariables`, that value is sent.

## [2.25.0] - 2026-12-22

### Added

- SDK init lifecycle status. Pass `onStatus` to `Wingify::init()` for updates, and call `$client->getStatus()` to read the current status. Both return a name from `SdkStatusCodeEnum`, for example `SDK_INITIALIZED`.

  `onStatus` is called with `SDK_INITIALIZING` when start begins. If the SDK is ready, you get `SDK_INITIALIZED`. If start failed, you get `SDK_INIT_FAILED`. If settings cannot be fetched or fail schema validation, `init()` still returns the client, and `$client->getStatus()` returns `SDK_INIT_FAILED`. If setup throws before a client is created, or required options are missing, `init()` returns `null`. After a successful start, `getStatus()` stays `SDK_INITIALIZED`. If `onStatus` throws, init still continues.

  ```php
  use wingify\Wingify;
  use wingify\Enums\SdkStatusCodeEnum;

  $wingifyClient = Wingify::init([
      'sdkKey' => '32-alpha-numeric-sdk-key',
      'accountId' => '123456',
      'onStatus' => function ($status) {
          echo $status . PHP_EOL;
          // SDK_INITIALIZING, SDK_INITIALIZED, SDK_INIT_FAILED
      },
  ]);

  $status = $wingifyClient->getStatus();
  echo ($status === SdkStatusCodeEnum::SDK_INITIALIZED) ? 'true' : 'false';
  ```

## [2.20.0] - 2026-11-10

### Added

- Added Force Users support for Rollout and Personalize rules. Users forced on receive the rule experience regardless of audience targeting or traffic percentage. Rollout Force Off hard-excludes users from that rollout (no audience/traffic fallback), matching dashboard "Users who don't get this experience". Personalize supports Force On only.

## [2.15.0] - 2026-09-10

### Added

- Enhanced `vwo_sdkUsageStats` event payload with `settingsFetchTime`, `sdkInitTime`, and `initConfig` (SDK initialization options).

## [2.12.0] - 2026-08-12

### Added

- **Internal events gating and sampling** for `vwo_fmeSdkInit`, `vwo_sdkUsageStats`, and `vwo_sdkDebug` to reduce internal event volume.

## [2.11.0] - 2026-08-06

### Fixed

- Fixed several bugs: wrong user ID in debug events, broken tracking URLs with special characters, mixed-up credentials when running multiple SDK instances, failed Gateway requests for some accounts, and PHP 8.4/8.5 deprecation warnings.

## [2.10.0] - 2026-07-04

### Added

- Support for **Web Testing pre-segmentation** in FME: campaign segmentation can use the `campaignVariation` operand. The SDK evaluates it against **`context.platformVariables.webTestingCampaigns`**, a map of Web Testing campaign ID → variation ID (plain object or JSON string). Supported operand values in settings: `122` (user in campaign), `122_2` (exact variation), `122_!1` (in campaign but not variation 1), `!122` (not in campaign).

## [2.5.0] - 2026-06-16

### Added
- User tracking support: sends a `vwo_feTrackUsage` event when user tracking is enabled for the account and no variation-shown impression was dispatched for the evaluation

## [2.0.0] - 2026-05-30

### Added

- This release introduces Wingify as the primary SDK branding and package namespace

    ```php
    use wingify\Wingify;

    $wingifyClient = Wingify::init([
        'sdkKey' => 'vwo_sdk_key',
        'accountId' => 'vwo_account_id',
    ]);

    // set user context
    $userContext = [ 'id' => 'unique_user_id'];

    // returns a flag object
    $getFlag = $wingifyClient->getFlag('feature_key', $userContext);

    // check if flag is enabled
    $isFlagEnabled = $getFlag['isEnabled'];

    // get variable
    $variableValue = $getFlag->getVariable('stringVar', 'default-value');

    // track event
    $trackRes = $wingifyClient->trackEvent('event-name', $userContext);

    // set Attribute
    $setAttribute = $wingifyClient->setAttribute('attribute-name', 'attribute-value', $userContext);

    ```