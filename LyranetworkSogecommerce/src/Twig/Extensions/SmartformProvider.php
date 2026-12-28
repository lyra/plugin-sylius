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
namespace Lyranetwork\Sogecommerce\Twig\Extensions;

use Lyranetwork\Sogecommerce\Form\Type\SyliusGatewayConfigurationType as GatewayConfiguration;
use Lyranetwork\Sogecommerce\Sdk\RestData;
use Lyranetwork\Sogecommerce\Sdk\Tools as SogecommerceTools;
use Lyranetwork\Sogecommerce\Service\ConfigService;
use Lyranetwork\Sogecommerce\Sdk\Form\Api as SogecommerceApi;
use Lyranetwork\Sogecommerce\Service\OrderService;

use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

use SM\Factory\FactoryInterface;

use Sylius\Component\Order\OrderTransitions;
use Sylius\Component\Locale\Context\LocaleContextInterface;

use Psr\Log\LoggerInterface;

use Symfony\Component\HttpFoundation\RequestStack;

class SmartformProvider extends AbstractExtension
{
    public const SESSION_ORDER_IDS_KEY = 'sogecommerce_smartform_order_ids';

    private const SESSION_ORDER_IDS_MAX = 10;

    /**
     * @var LoggerInterface
     */
    private $logger;

    /**
     * @var ConfigService
     */
    private $configService;

    /**
     * @var RestData
     */
    private $restData;

    /**
     * @var OrderService
     */
    private $orderService;

    /**
     * @var FactoryInterface
     */
    private $stateMachineFactory;

    /**
     * @var LocaleContextInterface
     */
    private  $localeContext;

    /**
     * @var RequestStack|null
     */
    private $requestStack;

    public function __construct(
        LoggerInterface $logger,
        ConfigService $configService,
        RestData $restData,
        OrderService $orderService,
        FactoryInterface $stateMachineFactory,
        LocaleContextInterface $localeContext,
        ?RequestStack $requestStack = null
    )
    {
        $this->logger = $logger;
        $this->configService = $configService;
        $this->restData = $restData;
        $this->orderService = $orderService;
        $this->stateMachineFactory = $stateMachineFactory;
        $this->localeContext = $localeContext;
        $this->requestStack = $requestStack;
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('sogecommerce_get_smartform_config', [$this, 'getSmartformConfig'], ['is_safe' => ['html']]),
            new TwigFunction('sogecommerce_get_smartform_token', [$this, 'getSmartformToken'], ['is_safe' => ['html']]),
        ];
    }

    public function getSmartformToken($order, $instanceCode): array
    {
        $this->logger->info("Start retrieving smartform token for payment page.");

        $orderStateMachine = $this->stateMachineFactory->get($order, OrderTransitions::GRAPH);
        if ($orderStateMachine->can('create')) {
            $orderStateMachine->apply('create');
        }

        $order = $this->orderService->get(strval($order->getId()));

        $this->allowOrderInSession($order->getId());

        $token = $this->restData->getToken($order, $instanceCode);

        return [
            'formToken' => $token
        ];
    }

    /**
     * Remember orders legitimately displayed to the current visitor, so that the form token
     * refresh endpoint only accepts these orders.
     */
    private function allowOrderInSession($orderId): void
    {
        $request = $this->requestStack ? $this->requestStack->getCurrentRequest() : null;
        if (! $orderId || ! $request || ! $request->hasSession()) {
            return;
        }

        $session = $request->getSession();
        $orderIds = $session->get(self::SESSION_ORDER_IDS_KEY, []);
        if (! is_array($orderIds)) {
            $orderIds = [];
        }

        $orderIds = array_values(array_diff($orderIds, [(string) $orderId]));
        $orderIds[] = (string) $orderId;

        $session->set(self::SESSION_ORDER_IDS_KEY, array_slice($orderIds, -self::SESSION_ORDER_IDS_MAX));
    }

    public function getSmartformConfig($instanceCode): array
    {
        $cardDataEntryMode = $this->configService->get(GatewayConfiguration::$ADVANCED_FIELDS . 'card_data_entry_mode', $instanceCode);
        $popinMode = $this->configService->get(GatewayConfiguration::$ADVANCED_FIELDS . 'rest_popin_mode', $instanceCode);
        $theme = $this->configService->get(GatewayConfiguration::$ADVANCED_FIELDS . 'rest_theme', $instanceCode);
        $compactMode = $this->configService->get(GatewayConfiguration::$ADVANCED_FIELDS . 'rest_compact_mode', $instanceCode);
        $jsClient = SogecommerceTools::getDefault('STATIC_URL');
        $pubKey = $this->restData->getPublicKey($instanceCode);
        $language = substr($this->localeContext->getLocaleCode(), 0, 2);

        return [
            'cardDataEntryMode' => $cardDataEntryMode,
            'popinMode' => $popinMode,
            'theme' => strtolower($theme),
            'compactMode' => $compactMode,
            'jsClient' => $jsClient,
            'pubKey' => $pubKey,
            'language' => $language,
        ];
    }
}