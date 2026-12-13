<?php

namespace KanboardTests\units;

require_once 'tests/units/Base.php';

use Kanboard\Plugin\OAuth2\User\GenericOAuth2UserProvider;

class GenericOAuth2UserProviderTest extends Base
{
    public function testGetKey()
    {
        $this->container['configModel']->save(array('oauth2_key_user_id' => 'id', 'oauth2_key_email' => 'email'));

        $user = new GenericOAuth2UserProvider($this->container, array('id' => 123));
        $this->assertSame(123, $user->getExternalId());
        $this->assertSame('', $user->getEmail());
    }

    public function testGetKeyWithCompositeKeys()
    {
        $this->container['configModel']->save(array(
            'oauth2_split_keys' => 1,
            'oauth2_key_user_id' => 'account.id',
            'oauth2_key_email' => 'account.contact.email',
            'oauth2_key_name' => 'account.id.name',
        ));

        $user = new GenericOAuth2UserProvider($this->container, array('account' => array('id' => 'abc')));
        $this->assertSame('abc', $user->getExternalId());
        $this->assertSame('', $user->getEmail());
        $this->assertSame('', $user->getName());

        $user = new GenericOAuth2UserProvider($this->container, array());
        $this->assertSame('', $user->getExternalId());
    }
}
