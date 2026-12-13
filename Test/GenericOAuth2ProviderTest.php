<?php

namespace KanboardTests\units;

require_once 'tests/units/Base.php';

use Kanboard\Core\Http\InvalidStatusException;
use Kanboard\Plugin\OAuth2\Auth\GenericOAuth2Provider;

class GenericOAuth2ProviderTest extends Base
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->container['httpClient'] = $this
            ->getMockBuilder('\Kanboard\Core\Http\Client')
            ->setConstructorArgs(array($this->container))
            ->onlyMethods(array('getJson', 'postForm'))
            ->getMock();

        $this->container['configModel']->save(array(
            'oauth2_token_url' => 'https://idp.example/token',
            'oauth2_user_api_url' => 'https://idp.example/userinfo',
            'oauth2_key_user_id' => 'id',
        ));
    }

    private function withAccessToken($token)
    {
        $this->container['httpClient']
            ->expects($this->once())
            ->method('postForm')
            ->willReturn(json_encode(array('token_type' => 'bearer', 'access_token' => $token)));
    }

    public function testAuthenticateFailsWithoutAccessToken()
    {
        $this->withAccessToken('');

        $this->container['httpClient']
            ->expects($this->never())
            ->method('getJson');

        $provider = new GenericOAuth2Provider($this->container);
        $this->assertFalse($provider->setCode('code')->authenticate());
        $this->assertNull($provider->getUser());
    }

    public function testAuthenticateFailsWhenProfileRequestFails()
    {
        $this->withAccessToken('token');

        $this->container['httpClient']
            ->expects($this->once())
            ->method('getJson')
            ->with('https://idp.example/userinfo', array('Authorization: Bearer token'), true)
            ->willThrowException(new InvalidStatusException('Request failed with status code 401', 401, ''));

        $provider = new GenericOAuth2Provider($this->container);
        $this->assertFalse($provider->setCode('code')->authenticate());
        $this->assertNull($provider->getUser());
    }

    public function testAuthenticateFailsWithoutUserId()
    {
        $this->withAccessToken('token');

        $this->container['httpClient']
            ->expects($this->once())
            ->method('getJson')
            ->willReturn(array('message' => 'Bad credentials'));

        $provider = new GenericOAuth2Provider($this->container);
        $this->assertFalse($provider->setCode('code')->authenticate());
        $this->assertNull($provider->getUser());
    }

    public function testAuthenticateFailsWithNonScalarUserId()
    {
        $this->withAccessToken('token');

        $this->container['httpClient']
            ->expects($this->once())
            ->method('getJson')
            ->willReturn(array('id' => array('nested' => 'value')));

        $provider = new GenericOAuth2Provider($this->container);
        $this->assertFalse($provider->setCode('code')->authenticate());
        $this->assertNull($provider->getUser());
    }

    public function testAuthenticateSucceeds()
    {
        $this->withAccessToken('token');

        $this->container['httpClient']
            ->expects($this->once())
            ->method('getJson')
            ->with('https://idp.example/userinfo', array('Authorization: Bearer token'), true)
            ->willReturn(array('id' => 123, 'login' => 'alice'));

        $provider = new GenericOAuth2Provider($this->container);
        $this->assertTrue($provider->setCode('code')->authenticate());
        $this->assertSame(123, $provider->getUser()->getExternalId());
    }
}
