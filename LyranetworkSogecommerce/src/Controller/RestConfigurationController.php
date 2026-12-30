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

namespace Lyranetwork\Sogecommerce\Controller;

use Sylius\Component\Channel\Repository\ChannelRepositoryInterface;
use Sylius\Component\Core\Model\ChannelInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

use Lyranetwork\Sogecommerce\Sdk\Form\Api as SogecommerceApi;
use Lyranetwork\Sogecommerce\Sdk\Rest\Api as SogecommerceRest;
use Lyranetwork\Sogecommerce\Sdk\Tools as SogecommerceTools;

use Psr\Log\LoggerInterface;

final class RestConfigurationController
{
    public const WIDGET_TOKEN_CSRF_ID = 'sogecommerce_rest_configuration_widget_token';

    public const CSRF_HEADER = 'X-CSRF-Token';

    /**
     * @param LoggerInterface $logger Logger for tracking status check operations
     * @param AuthorizationCheckerInterface $authorizationChecker Checker for admin access
     * @param CsrfTokenManagerInterface $csrfTokenManager Manager for validating CSRF tokens
     * @param ChannelRepositoryInterface $channelRepository Repository for accessing shop channels
     */
    public function __construct(
        private LoggerInterface $logger,
        private AuthorizationCheckerInterface $authorizationChecker,
        private CsrfTokenManagerInterface $csrfTokenManager,
        private ChannelRepositoryInterface $channelRepository
    ) {
    }

    /**
     * Get a form token for the configuration widget.
     *
     * @param Request $request The request object containing form configuration.
     * @return Response The response containing the mock token result in JSON format.
     */
    public function getWidgetToken(Request $request) : Response
    {
        if (! $this->authorizationChecker->isGranted('ROLE_ADMINISTRATION_ACCESS')) {
            throw new AccessDeniedHttpException();
        }

        $csrfToken = new CsrfToken(self::WIDGET_TOKEN_CSRF_ID, (string) $request->headers->get(self::CSRF_HEADER));
        if (! $this->csrfTokenManager->isTokenValid($csrfToken)) {
            throw new AccessDeniedHttpException('Invalid CSRF token.');
        }

        $formConfiguration = $request->request->all();

        if (empty($formConfiguration)) {
            $msg = 'No form configuration provided for widget token generation.';
            $this->logger->error($msg);

            return new Response($msg, Response::HTTP_BAD_REQUEST);
        }

        $siteId = $formConfiguration['shopId'];
        $key = $formConfiguration['privateKey'];

        $whiteLabel = $formConfiguration['payzenWhiteLabel'] ?? null;
        $restUrl = SogecommerceApi::getWhiteLabelUrl($whiteLabel, 'restUrl') ?? SogecommerceTools::getDefault('REST_URL');

        $currency = $this->resolveWidgetCurrency($formConfiguration['wsData']['currency'] ?? null, $whiteLabel);
        if (empty($currency)) {
            $msg = 'No currency could be found for widget token generation.';
            $this->logger->error($msg);

            return new Response($msg, Response::HTTP_BAD_REQUEST);
        }

        $params = array(
            "amount" => $formConfiguration['wsData']['amount'],
            "currency" => $currency,
            "orderId" => "myOrderId-999999",
            "formAction" => $formConfiguration['wsData']['formAction'],
            "customer" => array(
                'reference' => $formConfiguration['wsData']['customer']['reference'],
                "email" => "sample@example.com"
            )
        );

        $client = new SogecommerceRest($restUrl, $siteId, $key);
        $result = $client->post('V4/Charge/CreatePayment', json_encode($params));

        if ($result['status'] != 'SUCCESS') {
            $msg = "Error while creating form token for configuration widget: " . $result['answer']['errorMessage']
                . ' (' . $result['answer']['errorCode'] . ').';

            if (isset($result['answer']['detailedErrorMessage']) && ! empty($result['answer']['detailedErrorMessage'])) {
                $msg .= ' Detailed message: ' . $result['answer']['detailedErrorMessage'] . ' (' . $result['answer']['detailedErrorCode'] . ').';
            }

            $this->logger->error($msg);

            return new Response($msg, Response::HTTP_BAD_GATEWAY);
        }

        $this->logger->info("Form token created successfully for configuration widget.");

        return new Response(json_encode($result), Response::HTTP_OK);
    }

    /**
     * Resolve the currency used to create the widget form token.
     *
     * If a single channel is enabled in the shop, the base currency of this channel is used.
     * Otherwise, the currency sent by the widget is used.
     *
     * @param string|null $widgetCurrency The currency sent by the widget
     * @param string|null $whiteLabel The white label identifier
     * @return string|null The ISO 4217 alpha-3 currency code
     */
    private function resolveWidgetCurrency(?string $widgetCurrency, ?string $whiteLabel = null): ?string
    {
        $enabledChannels = $this->channelRepository->findBy(['enabled' => true]);

        if (count($enabledChannels) === 1
            && $enabledChannels[0] instanceof ChannelInterface
            && ($baseCurrency = $enabledChannels[0]->getBaseCurrency()) !== null) {
            // The default "EU" white label has no specific currency list.
            $currency = SogecommerceApi::findCurrencyByAlphaCode(
                $baseCurrency->getCode(),
                ($whiteLabel !== 'EU') ? (string) $whiteLabel : ''
            );

            return $currency ? $currency->getAlpha3() : null;
        }

        return $widgetCurrency;
    }
}