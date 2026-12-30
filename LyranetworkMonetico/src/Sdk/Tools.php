<?php
/**
 * Copyright © Lyra Network.
 * This file is part of Monetico Retail plugin for Sylius. See COPYING.md for license details.
 *
 * @author    Lyra Network (https://www.lyra.com)
 * @copyright Lyra Network
 * @license   https://opensource.org/licenses/mit-license.html The MIT License (MIT)
 */

declare(strict_types=1);

namespace Lyranetwork\Monetico\Sdk;

use Lyranetwork\Monetico\Sdk\Form\Api as MoneticoApi;

/**
 * Utility class providing constants, configuration defaults, and helper methods
 * for the Monetico Retail payment gateway integration.
 */
final class Tools
{
    /**
     * The payment gateway factory name used for identifying Monetico payment methods.
     */
    public const FACTORY_NAME = "monetico_sylius_payment";

    /**
     * The WERO payment mean brand code.
     */
    public const WERO_BRAND = 'WERO';

    /** @var string The gateway code identifier */
    private static string $GATEWAY_CODE = 'Monetico_Retail';

    /** @var string The gateway display name */
    private static string $GATEWAY_NAME = 'Monetico Retail';

    /** @var string The merchant Back Office name */
    private static string $BACKOFFICE_NAME = 'Monetico Retail';

    /** @var string The default context mode (TEST or PRODUCTION) */
    private static string $CTX_MODE = 'TEST';

    /** @var string The CMS identifier for tracking */
    private static string $CMS_IDENTIFIER = 'Sylius_2.x';

    /** @var string The support email address */
    private static string $SUPPORT_EMAIL = 'https://secure.gateway.monetico-retail.com/doc/fr-FR/support/index.html';

    /** @var string The current plugin version */
    private static string $PLUGIN_VERSION = '3.2.0';

    /** @var string The REST API base URL */
    private static string $REST_URL = 'https://api.gateway.monetico-retail.com/api-payment/';

    /** @var string The static resources base URL */
    private static string $STATIC_URL = 'https://static.gateway.monetico-retail.com/static/';

    /** @var string The epsilon resources path */
    private static string $EPSILON_PATH = 'js/epsilon/stable/';

    /** @var string The embedded form default theme */
    private static string $THEME = 'neon';

    /** @var string The default language */
    private static string $LANGUAGE = 'fr';

    /**
     * Available plugin features and their enabled status.
     *
     * @var array<string, bool>
     */
    public static array $pluginFeatures = [
        'prodfaq' => true,
        'whitelabelall' => false
    ];

    /**
     * Retrieves the default value of a static property by name.
     *
     * @param string $name The name of the static property to retrieve
     *
     * @return string The property value, or an empty string if not found
     */
    public static function getDefault(string $name): string
    {
        if (! isset(self::${$name})) {
            return '';
        }

        return self::${$name};
    }

    /**
     * Generates the contribution string containing CMS identifier, plugin version,
     * Sylius version, and PHP version information.
     *
     * @return string The formatted contribution string
     */
    public static function getContrib(): string
    {
        return self::getDefault('CMS_IDENTIFIER') . '_' . self::getDefault('PLUGIN_VERSION') . '/' . constant('Sylius\Bundle\CoreBundle\SyliusCoreBundle::VERSION') . '/' . MoneticoApi::shortPhpVersion();
    }

    public static function getEpsilonUrl(): string
    {
        return self::getDefault('STATIC_URL') . self::getDefault('EPSILON_PATH');
    }
}