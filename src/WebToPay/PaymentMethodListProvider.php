<?php

declare(strict_types=1);

/**
 * Loads data about payment methods and constructs payment method list object from that data
 * You need SimpleXML support to use this feature
 */
class WebToPay_PaymentMethodListProvider
{
    protected int $projectId;

    protected WebToPay_WebClient $webClient;

    /**
     * @var WebToPay_PaymentMethodList[]
     */
    protected array $methodListCache = [];

    /**
     * Builds various request URLs
     */
    protected WebToPay_UrlBuilder $urlBuilder;

    /**
     * Constructs object
     *
     * @throws WebToPayException if SimpleXML is not available
     */
    public function __construct(
        int $projectId,
        WebToPay_WebClient $webClient,
        WebToPay_UrlBuilder $urlBuilder
    ) {
        $this->projectId = $projectId;
        $this->webClient = $webClient;
        $this->urlBuilder = $urlBuilder;

        if (!WebToPay_Functions::function_exists('simplexml_load_string')) {
            throw new WebToPayException('You have to install libxml to use payment methods API');
        }
    }

    /**
     * @throws WebToPayException
     */
    public function getPaymentMethodList(?float $amount, ?string $currency): WebToPay_PaymentMethodList
    {
        $currency ??= 'EUR';
        $url = $this->urlBuilder->buildForPaymentsMethodList($this->projectId, (string) $amount, $currency);
        if (isset($this->methodListCache[$url])) {
            return $this->methodListCache[$url];
        }

        $rootNode = simplexml_load_string(
            $this->webClient->get($url),
            SimpleXMLElement::class,
            LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING
        );
        if ($rootNode === false || $rootNode->getName() !== 'payment_types_document') {
            throw new WebToPayException('Unable to load XML from remote server ' . $url, WebToPayException::E_SERVICE);
        }

        $methodList = new WebToPay_PaymentMethodList($this->projectId, $currency);
        $methodList->fromXmlNode($rootNode);
        if ($methodList->getCountries() !== []) {
            $this->methodListCache = [$url => $methodList];
        }

        return $methodList;
    }
}
