<?php

namespace KanboardTests\units;

require_once 'tests/units/Base.php';

use Kanboard\Core\Plugin\SchemaHandler;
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

    private function configure(array $values)
    {
        $this->container['configModel']->save($values + array(
            'oauth2_account_creation' => 1,
            'oauth2_key_user_id' => 'id',
            'oauth2_key_username' => 'login',
            'oauth2_key_name' => 'name',
            'oauth2_key_email' => 'email',
        ));

        // ConfigModel::save() does not clear the settings cached by an earlier get()
        $this->container['memoryCache']->flush();
    }

    private function user(array $profile)
    {
        return new GenericOAuth2UserProvider($this->container, $profile + array('id' => 'u1', 'login' => 'alice'));
    }

    public function testCreationDisabled()
    {
        $this->configure(array('oauth2_account_creation' => 0));

        $user = $this->user(array('email' => 'alice@example.com'));
        $this->assertFalse($user->isAccountCreationEnabled());
        $this->assertFalse($user->isUserCreationAllowed());
        $this->assertSame('', $user->getUsername());
        $this->assertSame(array(), $user->getExtraAttributes());
    }

    public function testCreationWithoutRestrictions()
    {
        $this->configure(array());

        $this->assertTrue($this->user(array())->isUserCreationAllowed());
    }

    public function testEmailDomains()
    {
        $this->configure(array('oauth2_email_domains' => ' @Example.com , example.org,'));

        foreach (array('alice@example.com', 'alice@EXAMPLE.COM', 'alice@example.org') as $email) {
            $this->assertTrue($this->user(array('email' => $email))->isUserCreationAllowed(), $email);
        }

        $refused = array(
            'alice@example.com.evil.net',
            'alice@sub.example.com',
            'alice@evilexample.com',
            'alice@',
            '@example.com',
            'example.com',
            '',
            array('alice@example.com'),
        );

        foreach ($refused as $email) {
            $this->assertFalse($this->user(array('email' => $email))->isUserCreationAllowed(), json_encode($email));
        }

        $this->assertFalse($this->user(array())->isUserCreationAllowed());
    }

    public function testEmailVerifiedClaim()
    {
        $this->configure(array('oauth2_email_domains' => 'example.com'));

        foreach (array(false, 'false', 0, null) as $verified) {
            $user = $this->user(array('email' => 'alice@example.com', 'email_verified' => $verified));
            $this->assertFalse($user->isUserCreationAllowed(), json_encode($verified));
        }

        foreach (array(true, 'true', 1) as $verified) {
            $user = $this->user(array('email' => 'alice@example.com', 'email_verified' => $verified));
            $this->assertTrue($user->isUserCreationAllowed(), json_encode($verified));
        }
    }

    public function testGroups()
    {
        $this->configure(array('oauth2_key_groups' => 'groups', 'oauth2_allowed_groups' => 'devs, ops, 42'));

        $allowed = array(
            array('devs'),
            array('qa', 'ops'),
            'devs',
            array(42),
            array(array('name' => 'qa'), 'ops'),
        );

        foreach ($allowed as $groups) {
            $this->assertTrue($this->user(array('groups' => $groups))->isUserCreationAllowed(), json_encode($groups));
        }

        $refused = array(
            array('qa'),
            array('devs-team'),
            array(),
            '',
            array(array('name' => 'devs')),
        );

        foreach ($refused as $groups) {
            $this->assertFalse($this->user(array('groups' => $groups))->isUserCreationAllowed(), json_encode($groups));
        }

        $this->assertFalse($this->user(array())->isUserCreationAllowed());
    }

    public function testGroupsRequireGroupsKey()
    {
        $this->configure(array('oauth2_allowed_groups' => 'devs'));

        $this->assertFalse($this->user(array('groups' => array('devs')))->isUserCreationAllowed());
    }

    public function testEmailDomainsAndGroups()
    {
        $this->configure(array(
            'oauth2_email_domains' => 'example.com',
            'oauth2_key_groups' => 'groups',
            'oauth2_allowed_groups' => 'devs',
        ));

        $this->assertTrue($this->user(array('email' => 'alice@example.com', 'groups' => array('devs')))->isUserCreationAllowed());
        $this->assertFalse($this->user(array('email' => 'alice@example.com', 'groups' => array('qa')))->isUserCreationAllowed());
        $this->assertFalse($this->user(array('email' => 'alice@other.com', 'groups' => array('devs')))->isUserCreationAllowed());
    }

    public function testRestrictionsDoNotChangeProfileSync()
    {
        $this->configure(array('oauth2_email_domains' => 'example.com'));

        $user = $this->user(array('email' => 'alice@other.com'));
        $this->assertFalse($user->isUserCreationAllowed());
        $this->assertTrue($user->isAccountCreationEnabled());
        $this->assertSame('alice', $user->getUsername());
        $this->assertSame(array('is_ldap_user' => 1, 'disable_login_form' => 1), $user->getExtraAttributes());
    }

    public function testGetExternalGroupIds()
    {
        $this->configure(array('oauth2_key_groups' => 'groups', 'oauth2_custom_group' => ' staff,, '));

        $user = $this->user(array('groups' => array(array('name' => 'qa'), 'devs', 'devs')));
        $this->assertSame(array('staff', 'devs'), $user->getExternalGroupIds());

        $this->configure(array('oauth2_key_group_filter' => 'ops, '));
        $user = $this->user(array('groups' => array('devs', 'ops')));
        $this->assertSame(array('staff', 'ops'), $user->getExternalGroupIds());
    }

    public function testGetExternalGroupIdsKeepsCustomGroupsWithoutProviderGroups()
    {
        $this->configure(array('oauth2_key_groups' => 'groups', 'oauth2_custom_group' => 'staff'));

        $this->assertSame(array('staff'), $this->user(array())->getExternalGroupIds());
        $this->assertSame(array('staff'), $this->user(array('groups' => array()))->getExternalGroupIds());
        $this->assertSame(array('staff'), $this->user(array('groups' => array(array('name' => 'qa'))))->getExternalGroupIds());
    }

    public function testSynchronizeAppliesRestrictionsToNewAccountsOnly()
    {
        $schemaHandler = new SchemaHandler($this->container);
        $schemaHandler->loadSchema('OAuth2');

        $this->configure(array('oauth2_email_domains' => 'example.com'));
        $count = $this->container['db']->table('users')->count();

        $refused = $this->user(array('id' => 'u1', 'login' => 'mallory', 'email' => 'mallory@other.com'));
        $this->assertEmpty($this->container['userSync']->synchronize($refused));
        $this->assertSame($count, $this->container['db']->table('users')->count());

        $allowed = $this->user(array('id' => 'u2', 'login' => 'bob', 'email' => 'bob@example.com'));
        $profile = $this->container['userSync']->synchronize($allowed);
        $this->assertSame('bob', $profile['username']);
        $this->assertSame($count + 1, $this->container['db']->table('users')->count());

        $userId = $this->container['userModel']->create(array('username' => 'carol', 'oauth2_user_id' => 'u3'));
        $existing = $this->user(array('id' => 'u3', 'login' => 'carol', 'name' => 'Carol', 'email' => 'carol@other.com'));
        $profile = $this->container['userSync']->synchronize($existing);
        $this->assertEquals($userId, $profile['id']);
        $this->assertSame('Carol', $profile['name']);
    }
}
