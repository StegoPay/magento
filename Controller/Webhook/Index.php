<?php
/**
 * StegoPay's signed webhooks (POST /cryptocurrency/webhook). Exempt from Magento's form key check: the request is
 * authenticated by its HMAC signature instead. Answers 2xx once handled; anything else is retried by StegoPay.
 *
 * @license OSL-3.0
 */

namespace StegoPay\Cryptocurrency\Controller\Webhook;

use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\CsrfAwareActionInterface;
use Magento\Framework\App\Request\Http as HttpRequest;
use Magento\Framework\App\Request\InvalidRequestException;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\RawFactory;
use StegoPay\Cryptocurrency\Core\Logic;
use StegoPay\Cryptocurrency\Model\Runtime;

class Index implements HttpPostActionInterface, CsrfAwareActionInterface
{
    private $request;
    private $runtime;
    private $raw;

    public function __construct(HttpRequest $request, Runtime $runtime, RawFactory $raw)
    {
        $this->request = $request;
        $this->runtime = $runtime;
        $this->raw = $raw;
    }

    public function execute()
    {
        $body = (string) $this->request->getContent();
        $ts = $this->request->getHeader('X-Stego-Timestamp') ?: null;
        $sig = $this->request->getHeader('X-Stego-Signature') ?: null;
        $now = time();
        $s = Logic::webhookMode($this->runtime->options(), $body, $ts, $sig, $now);
        if ($s === null) {
            [$code, $text] = [401, 'bad signature'];
        } else {
            [$code, $text] = Logic::webhook($body, $ts, $sig, $s, $this->runtime->client($s), $this->runtime->store(), $now);
        }
        return $this->raw->create()
            ->setHttpResponseCode($code)
            ->setHeader('Content-Type', 'text/plain; charset=utf-8', true)
            ->setHeader('Cache-Control', 'no-store', true)
            ->setContents($text);
    }

    public function createCsrfValidationException(RequestInterface $request): ?InvalidRequestException
    {
        return null;
    }

    public function validateForCsrf(RequestInterface $request): ?bool
    {
        return true;
    }
}
