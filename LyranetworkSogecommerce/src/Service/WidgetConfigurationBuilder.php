<?php
/**
 * Copyright © Lyra Network.
 * This file is part of Sogecommerce plugin for Sylius. See COPYING.md for license details.
 *
 * @author    Lyra Network <https://www.lyra.com>
 * @copyright Lyra Network
 * @license   https://opensource.org/licenses/mit-license.html The MIT License (MIT)
 */

declare(strict_types=1);

namespace Lyranetwork\Sogecommerce\Service;

use Lyranetwork\Sogecommerce\Form\Type\SyliusGatewayConfigurationType;

/**
 * Builds the default configuration widget model from legacy (1.x / 2.x) gateway configuration
 * and removes legacy configuration fields once they have been migrated into the widget.
 */
final class WidgetConfigurationBuilder
{
    /** @var array<string> Field prefixes used by legacy (1.x / 2.x) gateway configuration */
    private const LEGACY_FIELD_PREFIXES = [
        'sogecommerce_rest_api_',
        'sogecommerce_advanced_options_',
        'sogecommerce_payment_options_',
        'sogecommerce_restrictions_',
        'sogecommerce_threeds_',
    ];

    /** @var array<string> Fields of the current configuration that must be kept */
    private const CURRENT_FIELDS = [
        'sogecommerce_rest_api_widget',
        'sogecommerce_rest_api_check_url',
    ];

    /**
     * Builds the default widget models from legacy gateway configuration.
     *
     * @param array<string, mixed> $config The gateway configuration
     *
     * @return array<string, mixed>|null The default widget models, or null if no legacy configuration exists
     */
    public function buildDefaultConfiguration(array $config): ?array
    {
        $shopId = $this->getRestFieldValue($config, 'site_id');
        if (empty($shopId)) {
            return null;
        }

        // Widget only accepts an integer between 0 and 2 for retry.
        $retry = $this->getAdvancedFieldValue($config, 'rest_attempts');
        $retry = is_numeric($retry) && (int) $retry >= 0 && (int) $retry <= 2 ? (int) $retry : null;

        $shopMode = strtolower((string) $this->getRestFieldValue($config, 'context_mode'));

        // Legacy fields without value are omitted so that the widget does not receive values with an unexpected type.
        return ['activeModel' => ''] + $this->removeEmptyValues([
            'models' => [
                [
                    'id' => 'default',
                    'label' => 'default',
                    'shopMode' => in_array($shopMode, ['test', 'production'], true) ? $shopMode : null,
                    'shopConfig' => [
                        'shopId' => $shopId,
                        'keys' => [
                            'test' => [
                                'publicKey' => $this->getRestFieldValue($config, 'public_test_key'),
                                'privateKey' => $this->getRestFieldValue($config, 'private_test_key'),
                                'shaKey' => $this->getRestFieldValue($config, 'hmac_test_key'),
                            ],
                            'production' => [
                                'publicKey' => $this->getRestFieldValue($config, 'public_prod_key'),
                                'privateKey' => $this->getRestFieldValue($config, 'private_prod_key'),
                                'shaKey' => $this->getRestFieldValue($config, 'hmac_prod_key'),
                            ],
                        ],
                        'wsData' => [
                            'formAction' => $this->getAdvancedFieldValue($config, 'oneclick_payment') ? 'CUSTOMER_WALLET' : 'PAYMENT',
                            'transactionOptions' => [
                                'cardOptions' => [
                                    'retry' => $retry,
                                ],
                            ],
                        ],
                    ],
                    'formConfig' => [
                        'smartForm' => [
                            'displayOptions' => [
                                'cardHeader' => $this->getAdvancedFieldValue($config, 'payment_data_entry_mode') === 'MODE_EMBEDDED_EXT_WITH_LOGOS',
                                'cardsIntegrated' => false,
                            ],
                        ],
                    ],
                ],
            ],
        ]);
    }

    /**
     * Recursively removes null and empty string values, then arrays left empty.
     *
     * @param array<mixed> $data
     *
     * @return array<mixed>
     */
    private function removeEmptyValues(array $data): array
    {
        foreach ($data as $key => $value) {
            if (is_array($value)) {
                $value = $this->removeEmptyValues($value);
                $data[$key] = $value;
            }

            if ($value === null || $value === '' || $value === []) {
                unset($data[$key]);
            }
        }

        return $data;
    }

    /**
     * Removes all legacy configuration fields from gateway configuration when the widget configuration holds models.
     *
     * @param array<string, mixed> $config The gateway configuration
     *
     * @return array<string, mixed> The cleaned gateway configuration
     */
    public function removeLegacyConfiguration(array $config): array
    {
        $widget = json_decode((string) ($config[SyliusGatewayConfigurationType::$REST_FIELDS . 'widget'] ?? ''), true);
        if (! is_array($widget) || empty($widget['models'])) {
            return $config;
        }

        foreach (array_keys($config) as $key) {
            if (in_array($key, self::CURRENT_FIELDS, true) || ! $this->isLegacyField((string) $key)) {
                continue;
            }

            unset($config[$key]);
        }

        return $config;
    }

    private function isLegacyField(string $key): bool
    {
        foreach (self::LEGACY_FIELD_PREFIXES as $prefix) {
            if (str_starts_with($key, $prefix)) {
                return true;
            }
        }

        return false;
    }

    private function getRestFieldValue(array $config, string $key): mixed
    {
        return $config[SyliusGatewayConfigurationType::$REST_FIELDS . $key] ?? '';
    }

    private function getAdvancedFieldValue(array $config, string $key): mixed
    {
        return $config[SyliusGatewayConfigurationType::$ADVANCED_FIELDS . $key] ?? '';
    }
}
