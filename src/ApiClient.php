<?php

namespace CatLab\Accounts\Client;

use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\ClientException;

/**
 * Class ApiClient
 * @package CatLab\Accounts\Client
 */
class ApiClient
{
    /**
     * @var User
     */
    private $user;

    /** Seconds to establish the connection. */
    const CONNECT_TIMEOUT = 5;

    /** Seconds for the whole request; mail delivery through accounts can take a few. */
    const REQUEST_TIMEOUT = 30;

    /**
     * @var ClientInterface|null
     */
    private $httpClient;

    /**
     * @param null $user
     */
    public function __construct($user = null)
    {
        $this->user = $user;
    }

    /**
     * Override the Guzzle client (tests, custom middleware).
     * @param ClientInterface $httpClient
     * @return $this
     */
    public function setHttpClient(ClientInterface $httpClient)
    {
        $this->httpClient = $httpClient;
        return $this;
    }

    /**
     * @return ClientInterface
     */
    protected function getHttpClient()
    {
        if (!$this->httpClient) {
            // Never wait forever on accounts: a hung request would otherwise
            // block the caller until PHP's max_execution_time.
            $this->httpClient = new \GuzzleHttp\Client([
                'connect_timeout' => self::CONNECT_TIMEOUT,
                'timeout' => self::REQUEST_TIMEOUT
            ]);
        }
        return $this->httpClient;
    }

    /**
     * Create an order for the user.
     *
     * Authenticates as the product (client credentials, see
     * getProductAuthorizationHeaders()); the user is identified by the
     * numeric accounts id in the url. Requires a user with a catlab_id.
     *
     * @param array $data items, callback, partner, maxTransactionFee, and
     *   `guest` (true when the buyer was not logged in at the product: the
     *   pay page then hides the profile's billing details and invoice option
     *   from whoever holds the pay URL)
     * @return mixed
     * @throws \LogicException when no user (or no catlab_id) is set
     */
    public function createOrder($data)
    {
        $client = $this->getHttpClient();

        $url = $this->getUrl('users/' . $this->requireUserId() . '/orders');

        $headers = $this->getProductAuthorizationHeaders();

        $res = $client->post(
            $url,
            [
                'headers' => $headers,
                'json' =>$data
            ]
        );

        $data = json_decode($res->getBody(), true);
        if (!$data) {
            throw new \LogicException("Could not decode create order json api request: " . $res->getBody());
        }

        return $data;
    }

    /**
     * @param $id
     * @param bool $expanded
     * @return mixed
     */
    public function getOrder($id, $expanded = false)
    {
        $client = $this->getHttpClient();

        $url = $this->getUrl('orders/' . $id);

        if ($expanded) {
            $url .= '?expanded=1';
        }

        // GET orders/{id} is readable by the product that created the order
        // (client credentials). The product always owns its orders and its
        // credentials never expire, so the order sync keeps working after
        // the user's access token has expired.
        $headers = $this->getProductAuthorizationHeaders();

        $res = $client->get(
            $url,
            [
                'headers' => $headers
            ]
        );

        $data = json_decode($res->getBody(), true);
        if (!$data) {
            throw new \LogicException("Could not decode create order json api request: " . $res->getBody());
        }

        return $data;
    }

    /**
     * Find or create an accounts user by email, for a guest checkout.
     *
     * Authenticates as the product (client credentials); accounts only
     * allows products flagged `product_can_create_users`. The answer is the
     * same for an existing and a new address. A new user has no password and
     * is not verified: never treat the result as proof that the visitor owns
     * the address, and never log them in on it.
     *
     * Optional `$attributes` (`firstName`, `lastName`) are stored only when
     * accounts creates a new user; an existing account is never changed.
     *
     * Needs no user on the client (construct it with null).
     *
     * @param string $email
     * @param string $language two-letter language code (nl, en, ...)
     * @param array $attributes optional: 'firstName', 'lastName' (max 255 chars each)
     * @return int the numeric accounts user id (catlab_id)
     * @throws \GuzzleHttp\Exception\GuzzleException on any non-2xx response
     * @throws \LogicException on an unexpected response body
     */
    public function findOrCreateUser($email, $language = 'en', array $attributes = [])
    {
        $client = $this->getHttpClient();

        $body = [
            'email' => $email,
            'language' => $language
        ];
        foreach ([ 'firstName', 'lastName' ] as $field) {
            if (isset($attributes[$field]) && $attributes[$field] !== '') {
                $body[$field] = $attributes[$field];
            }
        }

        $res = $client->post(
            $this->getUrl('users'),
            [
                'headers' => $this->getProductAuthorizationHeaders(),
                'json' => $body
            ]
        );

        $data = json_decode($res->getBody(), true);
        if (!$data || !isset($data['id'])) {
            throw new \LogicException("Could not decode find-or-create user json api request: " . $res->getBody());
        }

        return intval($data['id']);
    }

    /**
     * Cancel one of this product's pending orders (e.g. an unpaid checkout
     * whose seat should be released).
     *
     * Authenticates as the product (client credentials). Accounts answers
     * 409 while a payment for the order is still in progress, which surfaces
     * as a \GuzzleHttp\Exception\ClientException: leave the order pending
     * and try again later. An order that is no longer pending is left alone.
     *
     * @param int|string $orderId
     * @return array [ 'id' => ..., 'status' => 'CANCELLED'|'ACCEPTED'|... ]
     * @throws \GuzzleHttp\Exception\GuzzleException on any non-2xx response
     * @throws \LogicException on an unexpected response body
     */
    public function cancelOrder($orderId)
    {
        $client = $this->getHttpClient();

        $res = $client->post(
            $this->getUrl('orders/' . $orderId . '/cancel'),
            [
                'headers' => $this->getProductAuthorizationHeaders(),
                'json' => new \stdClass()
            ]
        );

        $data = json_decode($res->getBody(), true);
        if (!$data || !isset($data['status'])) {
            throw new \LogicException("Could not decode cancel order json api request: " . $res->getBody());
        }

        return $data;
    }

    /**
     * Refund an order.
     *
     * Authenticates as the product (client credentials) AND carries the
     * order's refund token, which the create call returned once and no GET
     * returns: the product's environment and its database must both be
     * intact for a refund to be possible.
     *
     * Money moves on the other side of this call, so a timeout is NOT a
     * failure -- the caller must re-read the order rather than assume.
     *
     * @param int|string $orderId
     * @param string $refundToken as returned in `refundToken` by createOrder()
     * @param float $amount the order total the caller believes it is refunding
     * @param string $reason recorded on accounts' payment log
     * @return mixed
     * @throws \GuzzleHttp\Exception\GuzzleException on any non-2xx response
     */
    public function refundOrder($orderId, $refundToken, $amount, $reason = 'api')
    {
        $client = $this->getHttpClient();

        $url = $this->getUrl('orders/' . $orderId . '/refund');

        $headers = $this->getProductAuthorizationHeaders();

        $res = $client->post(
            $url,
            [
                'headers' => $headers,
                'json' => [
                    'refundToken' => $refundToken,
                    'amount' => $amount,
                    'reason' => $reason
                ]
            ]
        );

        $data = json_decode($res->getBody(), true);
        if (!$data) {
            throw new \LogicException("Could not decode refund order json api request: " . $res->getBody());
        }

        return $data;
    }

    /**
     * Send an email to the user
     * (or to a target on behalf of the user; reply-to is the user's address)
     *
     * Authenticates as the product (client credentials, see
     * getProductAuthorizationHeaders()); the user is identified by the
     * numeric accounts id in the url. Requires a user with a catlab_id.
     *
     * Accounts queues the mail and sends it within a minute.
     *
     * @param $subject
     * @param $body
     * @param null $target
     * @param string|null $fromName sender's display name (e.g. the
     *   organisation); null for Accounts' default. The address is always
     *   Accounts' own.
     * @param array[] $attachments files to send with the mail. Each item is
     *   ['filename' => string, 'contentType' => string, 'content' => string]
     *   with the RAW file content; this method does the base64 step.
     *   Accounts (from the release that follows 2026-11-30) allows at most
     *   3 attachments and 256 KB together, and only text/calendar with a
     *   filename that ends in .ics. It answers 400 for anything else and
     *   sends no mail, so Guzzle throws a ClientException: the caller
     *   decides whether to send the mail again without the file. A request
     *   without attachments is the same form post as before.
     * @return mixed
     * @throws \LogicException when no user (or no catlab_id) is set
     */
    public function sendEmail($subject, $body, $target = null, $fromName = null, array $attachments = [])
    {
        $client = $this->getHttpClient();

        $url = $this->getUrl('users/' . $this->requireUserId() . '/mail');

        $headers = $this->getProductAuthorizationHeaders();

        $fields = [
            'subject' => $subject,
            'body' => $body,
            'target' => $target,
            'fromName' => $fromName
        ];

        if (count($attachments) > 0) {
            // Accounts reads attachments from a JSON body only.
            $fields['attachments'] = [];
            foreach ($attachments as $attachment) {
                $fields['attachments'][] = [
                    'filename' => $attachment['filename'],
                    'contentType' => $attachment['contentType'],
                    'content' => base64_encode($attachment['content'])
                ];
            }
            $options = [ 'headers' => $headers, 'json' => $fields ];
        } else {
            $options = [ 'headers' => $headers, 'form_params' => $fields ];
        }

        $res = $client->post($url, $options);

        $data = json_decode($res->getBody(), true);
        if (!$data) {
            throw new \LogicException("Could not decode create order json api request: " . $res->getBody());
        }

        return $data;
    }

    /**
     * @return string
     */
    public function getJsConnectToken()
    {
        $client = $this->getHttpClient();

        $url = $this->getUrl('users/me/jsconnect');

        $headers = $this->getUserAuthorizationHeaders();

        $res = $client->get(
            $url,
            [
                'headers' => $headers
            ]
        );

        $data = json_decode($res->getBody(), true);
        if (!$data) {
            throw new \LogicException("Could not decode create order json api request: " . $res->getBody());
        }

        return $data['jsConnect'];
    }

    /**
     * Generate an url to a page on the catlab accounts portal.
     *
     * The link logs the user in on accounts through an `authcode` parameter.
     * This mints a single-use login token (valid for 15 minutes) for that,
     * so the url never carries the user's long-lived access token through
     * browser history, referrers and logs. When the token cannot be minted
     * this throws rather than falling back to the access token.
     *
     * @param $path
     * @param array $parameters
     * @return string
     * @throws \RuntimeException when no login token could be minted
     */
    public function getAccountLink($path, $parameters = [])
    {
        $url = \Config::get('services.catlab.url') . $path;

        $parameters['authcode'] = $this->createLoginToken();

        return $url .= '?' . http_build_query($parameters);
    }

    /**
     * Mint a single-use login token for the current user.
     *
     * POST users/me/login-token with the user's bearer token; accounts
     * answers 200 {"token": "<opaque>", "expires": <unix timestamp>}. The
     * token is single-use and expires 15 minutes after minting.
     *
     * @return string
     * @throws \RuntimeException on a non-200 response, a transport error or
     *   an unexpected body; the live access token must never end up in a url,
     *   so there is deliberately no fallback.
     */
    protected function createLoginToken()
    {
        if (!$this->user || !$this->user->catlab_access_token) {
            throw new \RuntimeException(
                'ApiClient: cannot mint a login token without a user with a catlab_access_token.'
            );
        }

        try {
            $res = $this->getHttpClient()->post(
                $this->getUrl('users/me/login-token'),
                [
                    'headers' => $this->getUserAuthorizationHeaders(),
                    'http_errors' => false
                ]
            );
        } catch (\Exception $e) {
            throw new \RuntimeException(
                'ApiClient: could not mint a login token on accounts: ' . $e->getMessage(),
                0,
                $e
            );
        }

        if ($res->getStatusCode() !== 200) {
            throw new \RuntimeException(
                'ApiClient: accounts refused to mint a login token (HTTP ' . $res->getStatusCode() . ').'
            );
        }

        $data = json_decode($res->getBody(), true);
        if (!is_array($data) || empty($data['token']) || !is_string($data['token'])) {
            throw new \RuntimeException(
                'ApiClient: unexpected login token response from accounts: ' . $res->getBody()
            );
        }

        return $data['token'];
    }

    /**
     * Authorization header for calls made on behalf of the user (bearer token).
     * @return string[]
     */
    protected function getUserAuthorizationHeaders()
    {
        $headers = [];
        if ($this->user) {
            $headers['Authorization'] = 'Bearer ' . $this->user->catlab_access_token;
        }
        return $headers;
    }

    /**
     * Authorization header for calls made by the product itself: HTTP Basic
     * with services.catlab.client_id / client_secret (RFC 6749 §2.3.1).
     *
     * CATLAB_CLIENT_ID and CATLAB_CLIENT_SECRET must be set (see
     * config/services.php): accounts rejects a user token on the product
     * routes (createOrder, sendEmail, getOrder), so there is no bearer
     * fallback and a missing configuration is a deployment error.
     *
     * @return string[]
     * @throws \LogicException when the client credentials are not configured
     */
    protected function getProductAuthorizationHeaders()
    {
        $clientId = \Config::get('services.catlab.client_id');
        $clientSecret = \Config::get('services.catlab.client_secret');

        if (!$clientId || !$clientSecret) {
            throw new \LogicException(
                'services.catlab.client_id / client_secret are not configured; ' .
                'set CATLAB_CLIENT_ID and CATLAB_CLIENT_SECRET.'
            );
        }

        return [
            'Authorization' => 'Basic ' . base64_encode($clientId . ':' . $clientSecret)
        ];
    }

    /**
     * Numeric accounts id of the current user, for routes that take the user
     * id in the url. Product-authenticated routes do not accept "me", so a
     * missing user is a programming error rather than something to send along.
     * @return int
     * @throws \LogicException
     */
    protected function requireUserId()
    {
        if (!$this->user || !$this->user->catlab_id) {
            throw new \LogicException(
                'ApiClient needs a user with a catlab_id for this call; ' .
                'construct it with the user (new ApiClient($user)).'
            );
        }
        return $this->user->catlab_id;
    }

    protected function getUrl($path)
    {
        return \Config::get('services.catlab.url') . '/api/1.0/' . $path;
    }
}
