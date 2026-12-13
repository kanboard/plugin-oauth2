<?php

namespace Kanboard\Plugin\OAuth2\User;

use Kanboard\Core\Base;
use Kanboard\Core\User\UserProviderInterface;
use Pimple\Container;

/**
 * GenericOAuth2UserProvider
 *
 * @package  Kanboard\User
 * @author   Frederic Guillot
 */
class GenericOAuth2UserProvider extends Base implements UserProviderInterface
{
    /**
     * @var array
     */
    protected $userData = array();

    /**
     * Constructor
     *
     * @access public
     * @param  Container $container
     * @param  array $user
     */
    public function __construct(Container $container, array $user)
    {
        parent::__construct($container);
        $this->userData = $user;
    }

    /**
     * Return true to allow automatic user creation
     *
     * Kanboard asks only when no account is linked to this OAuth2 user yet,
     * so the restrictions below never apply to existing accounts.
     *
     * @access public
     * @return boolean
     */
    public function isUserCreationAllowed()
    {
        return $this->isAccountCreationEnabled() && $this->isEmailDomainAllowed() && $this->isGroupAllowed();
    }

    /**
     * Return true if the "Allow Account Creation" setting is enabled
     *
     * @access public
     * @return boolean
     */
    public function isAccountCreationEnabled()
    {
        return $this->configModel->get('oauth2_account_creation', 0) == 1;
    }

    /**
     * Return true if no email domain is configured, or if the verified user email is in one of them
     *
     * @access protected
     * @return boolean
     */
    protected function isEmailDomainAllowed()
    {
        $allowedDomains = array_filter(array_map(function ($domain) {
            return strtolower(ltrim($domain, '@'));
        }, $this->getConfigList('oauth2_email_domains')), 'strlen');

        if (empty($allowedDomains)) {
            return true;
        }

        $email = $this->getEmail();
        $position = is_string($email) ? strrpos($email, '@') : false;

        if (empty($position)) {
            $this->logCreationRefused('no valid email address');
            return false;
        }

        if (array_key_exists('email_verified', $this->userData) && ! filter_var($this->userData['email_verified'], FILTER_VALIDATE_BOOLEAN)) {
            $this->logCreationRefused('email address not verified');
            return false;
        }

        $domain = strtolower(substr($email, $position + 1));

        if (! in_array($domain, $allowedDomains, true)) {
            $this->logCreationRefused('email domain "'.$domain.'" not allowed');
            return false;
        }

        return true;
    }

    /**
     * Return true if no group is configured, or if the user belongs to one of them
     *
     * @access protected
     * @return boolean
     */
    protected function isGroupAllowed()
    {
        $allowedGroups = $this->getConfigList('oauth2_allowed_groups');

        if (empty($allowedGroups)) {
            return true;
        }

        if (empty($this->configModel->get('oauth2_key_groups'))) {
            $this->logger->error('OAuth2: account creation refused: restricting it to groups requires the "Groups Key" setting');
            return false;
        }

        foreach ($this->getProviderGroups() as $group) {
            if (in_array((string) $group, $allowedGroups, true)) {
                return true;
            }
        }

        $this->logCreationRefused('not in an allowed group');
        return false;
    }

    /**
     * Get username
     *
     * @access public
     * @return string
     */
    public function getUsername()
    {
        if ($this->isAccountCreationEnabled()) {
            return $this->getKey('oauth2_key_username');
        }

        return '';
    }

    /**
     * Get external id column name
     *
     * @access public
     * @return string
     */
    public function getExternalIdColumn()
    {
        return 'oauth2_user_id';
    }

    /**
     * Get extra user attributes
     *
     * @access public
     * @return array
     */
    public function getExtraAttributes()
    {
        if ($this->isAccountCreationEnabled()) {
            return array(
                'is_ldap_user' => 1,
                'disable_login_form' => 1,
            );
        }

        return array();
    }

    /**
     * Get internal id
     *
     * If a value is returned the user properties won't be updated in the local database
     *
     * @access public
     * @return integer
     */
    public function getInternalId()
    {
        return '';
    }

    /**
     * Get external id
     *
     * @access public
     * @return string
     */
    public function getExternalId()
    {
        return $this->getKey('oauth2_key_user_id');
    }

    /**
     * Get user role
     *
     * Return an empty string to not override role stored in the database
     *
     * @access public
     * @return string
     */
    public function getRole()
    {
        return '';
    }

    /**
     * Get user full name
     *
     * @access public
     * @return string
     */
    public function getName()
    {
        return $this->getKey('oauth2_key_name');
    }

    /**
     * Get user email
     *
     * @access public
     * @return string
     */
    public function getEmail()
    {
        return $this->getKey('oauth2_key_email');
    }

    /**
     * Check if group is in filter
     *
     * @access protected
     * @param string $group
     * @return boolean
     */
    protected function isGroupInFilter(string $group, array $filter) 
    {
        if (empty($filter)) {
            $this->logger->debug('OAuth2: No group specified in filter. All provided groups will be used.');
            return true;
        } else {
            if (in_array($group, $filter)) {
                return true;
            } else {
                return false;
            }
        }
    }

    /**
     * Get external group ids
     *
     * A synchronization is done at login time,
     * the user will be member of those groups if they exists in the database
     *
     * @access public
     * @return string[]
     */
    public function getExternalGroupIds()
    {
        $key = 'oauth2_key_groups';
        
        $filteredGroups = array();
        
        // Fixed custom groups
        foreach ($this->getConfigList('oauth2_custom_group') as $group) {
            $this->groupModel->getOrCreateExternalGroupId($group, $group);
            array_push($filteredGroups, $group);
        }


        if (empty($this->configModel->get($key))) {
            return $filteredGroups;
        }

        $groups = $this->getProviderGroups();

        if (empty($groups)) {
            $this->logger->debug('OAuth2: '.$this->getUsername().' has no groups');
            return $filteredGroups;
        }

        $this->logger->debug('OAuth2: '.$this->getUsername().' groups are '. join(',', $groups));

        $groupFilter = $this->getConfigList('oauth2_key_group_filter');

        foreach ($groups as $group) {
            if ( $this->isGroupInFilter($group, $groupFilter)) {
                $this->groupModel->getOrCreateExternalGroupId($group, $group);
                array_push($filteredGroups, $group);
            } else {
                $this->logger->debug('OAuth2: '.$group.' will be ignored.');
            }
        }

        return $filteredGroups;
    }

    /**
     * Get the groups returned by the provider, without duplicates
     *
     * Values that are not strings or integers, such as nested objects, are ignored.
     *
     * @access protected
     * @return array
     */
    protected function getProviderGroups()
    {
        if (empty($this->configModel->get('oauth2_key_groups'))) {
            return array();
        }

        $groups = $this->getKey('oauth2_key_groups');

        if (empty($groups)) {
            return array();
        }

        if (! is_array($groups)) {
            $groups = array($groups);
        }

        $groups = array_filter($groups, function ($group) {
            return is_string($group) || is_int($group);
        });

        return array_values(array_unique($groups));
    }

    /**
     * Get a comma-separated setting as a list of trimmed, non-empty values
     *
     * @access protected
     * @param  string $key
     * @return string[]
     */
    protected function getConfigList($key)
    {
        $values = array_map('trim', explode(',', (string) $this->configModel->get($key)));

        return array_values(array_filter($values, 'strlen'));
    }

    /**
     * Log why a new account was not created
     *
     * @access protected
     * @param  string $reason
     */
    protected function logCreationRefused($reason)
    {
        $this->logger->info('OAuth2: account creation refused for user ID "'.$this->getExternalId().'": '.$reason);
    }

    protected function getKey($key)
    {
        if($this->configModel->get('oauth2_split_keys') == 1) {
            $key   = explode('.', $this->configModel->get($key));
            $value = $this->userData;
            foreach ($key as $k) {
                if (! is_array($value) || ! isset($value[$k])) {
                    return '';
                }
                $value = $value[$k];
            }
            return $value;
        } else {
            $key = $this->configModel->get($key);
            if(empty($key)) {
                return '';
            }

            return isset($this->userData[$key]) ? $this->userData[$key] : '';
        }
    }
}
