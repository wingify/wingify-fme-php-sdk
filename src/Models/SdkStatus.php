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

namespace wingify\Models;

use wingify\Enums\SdkStatusCodeEnum;

/**
 * Notify helper for SDK init status names, for example SDK_INITIALIZED.
 */
class SdkStatus
{
    /**
     * Call onStatus with the status name.
     * Do nothing if there is no callback, or if this status is unknown.
     * If the callback throws, init still continues.
     *
     * @param mixed $onStatus
     * @param string $statusCode
     * @return void
     */
    public static function notifySdkStatus($onStatus, $statusCode)
    {
        if (!is_callable($onStatus)) {
            return;
        }
        if (!in_array($statusCode, SdkStatusCodeEnum::getValues(), true)) {
            return;
        }
        try {
            call_user_func($onStatus, $statusCode);
        } catch (\Throwable $error) {
            // If the callback throws, init still continues.
        }
    }
}
