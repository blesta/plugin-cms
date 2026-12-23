<?php
/**
 * CMS plugin handler
 *
 * @package blesta
 * @subpackage plugins.cms
 * @copyright Copyright (c) 2010, Phillips Data, Inc.
 * @license http://www.blesta.com/license/ The Blesta License Agreement
 * @link http://www.blesta.com/ Blesta
 */
class CmsPlugin extends Plugin
{
    public function __construct()
    {
        $this->loadConfig(dirname(__FILE__) . DS . 'config.json');

        Language::loadLang('cms_plugin', null, dirname(__FILE__) . DS . 'language' . DS);
    }

    /**
     * Performs any necessary bootstraping actions
     *
     * @param int $plugin_id The ID of the plugin being installed
     */
    public function install($plugin_id)
    {
        if (!isset($this->Record)) {
            Loader::loadComponents($this, ['Input', 'Record']);
        }

        Configure::load('cms', dirname(__FILE__) . DS . 'config' . DS);

        // Remove any staff access left over from a previous installation
        try {
            $this->removeStaffPermissions($plugin_id);
        } catch (Exception $e) {
            // Error removing... no permission?
            $this->Input->setErrors(['db'=> ['create'=>$e->getMessage()]]);
            return;
        }

        // Add the CMS tables, *IFF* not already added
        try {
            $this->Record->
                setField('uri', ['type'=>'varchar', 'size'=>255])->
                setField('company_id', ['type'=>'int', 'size'=>10, 'unsigned'=>true])->
                setField('lang', ['type'=>'varchar', 'size'=>5, 'default' => 'en_us'])->
                setField('title', ['type'=>'varchar', 'size'=>255])->
                setField('content', ['type'=>'text'])->
                setField('content_type', ['type'=>'enum', 'size'=>"'text','wysiwyg','md'"])->
                setKey(['uri', 'company_id', 'lang'], 'primary')->
                create('cms_pages', true);

            // Install default index page
            $vars = [
                'uri' => '/',
                'company_id' => Configure::get('Blesta.company_id'),
                'lang' => 'en_us',
                'title' => Language::_('CmsPlugin.index.title', true),
                'content' => Configure::get('Cms.index.content_install_notice') . Configure::get('Cms.index.content')
            ];

            // Add the index page
            $fields = ['uri', 'company_id', 'lang', 'title', 'content'];
            try {
                // Attempt to add the page
                $this->Record->insert('cms_pages', $vars, $fields);
            } catch (Exception $e) {
                // Do nothing; re-use the existing entry
            }
        } catch (Exception $e) {
            // Error adding... no permission?
            $this->Input->setErrors(['db'=> ['create'=>$e->getMessage()]]);
            return;
        }
    }

    /**
     * Performs migration of data from $current_version (the current installed version)
     * to the given file set version
     *
     * @param string $current_version The current installed version of this plugin
     * @param int $plugin_id The ID of the plugin being upgraded
     */
    public function upgrade($current_version, $plugin_id)
    {
        if (!isset($this->Record)) {
            Loader::loadComponents($this, ['Record']);
        }

        // Upgrade if possible
        if (version_compare($this->getVersion(), $current_version, '>')) {
            Configure::load('cms', dirname(__FILE__) . DS . 'config' . DS);

            // Upgrade to v1.0.2
            if (version_compare($current_version, '1.0.2', '<')) {
                // Update the index page for all companies
                $index_pages = $this->Record->select()->from('cms_pages')->where('uri', '=', '/')->fetchAll();

                // Replace order URL
                foreach ($index_pages as $index_page) {
                    $new_content = str_replace('{base_url}order/', '{blesta_url}order/', $index_page->content);

                    $vars = ['content' => $new_content];
                    $this->Record->where('uri', '=', '/')->where('company_id', '=', $index_page->company_id)->
                        update('cms_pages', $vars, ['content']);
                }
            }

            // Upgrade to v2.0.0
            if (version_compare($current_version, '2.0.0', '<')) {
                // Replace the index page for all companies
                $index_pages = $this->Record->select()->from('cms_pages')->where('uri', '=', '/')->fetchAll();
                $vars = ['content' => Configure::get('Cms.index.content')];

                foreach ($index_pages as $index_page) {
                    // Update the default page title
                    $vars['title'] = ($index_page->title == 'Portal'
                        ? Language::_('CmsPlugin.index.title', true)
                        : $index_page->title
                    );

                    $this->Record->where('uri', '=', '/')->where('company_id', '=', $index_page->company_id)->
                        update('cms_pages', $vars, ['content', 'title']);
                }
            }

            // Upgrade to v2.2.0
            if (version_compare($current_version, '2.2.0', '<')) {
                // Replace the index page for all companies
                $index_pages = $this->Record->select()->from('cms_pages')->where('uri', '=', '/')->fetchAll();

                foreach ($index_pages as $index_page) {
                    // Update conditionals in the body to check that each plugin is enabled
                    $search_replace = [
                        '{% if plugins.support_manager %}' => '{% if plugins.support_manager.enabled %}',
                        '{% if plugins.order %}' => '{% if plugins.order.enabled %}',
                        '{% if plugins.download_manager %}' => '{% if plugins.download_manager.enabled %}'
                    ];
                    $vars = [
                        'content' => str_replace(
                            array_keys($search_replace),
                            array_values($search_replace),
                            $index_page->content
                        )
                    ];

                    $this->Record->where('uri', '=', '/')->where('company_id', '=', $index_page->company_id)->
                        update('cms_pages', $vars, ['content']);
                }
            }

            // Upgrade to v2.8.0
            if (version_compare($current_version, '2.8.0', '<')) {
                Loader::loadModels($this, ['Companies']);

                // Add "lang" column to the cms_pages table
                $this->Record->query('ALTER TABLE `cms_pages` ADD `lang` VARCHAR(5) NOT NULL DEFAULT \'en_us\' AFTER `company_id`;');
                $this->Record->query(
                    'ALTER TABLE `cms_pages` DROP PRIMARY KEY, ADD PRIMARY KEY(`uri`, `company_id`, `lang`);'
                );

                // Sets the default language for index page for all companies
                $index_pages = $this->Record->select()->from('cms_pages')->where('uri', '=', '/')->fetchAll();

                foreach ($index_pages as $index_page) {
                    // Get company language
                    $lang = $this->Companies->getSetting($index_page->company_id, 'language');

                    // Update index page
                    $this->Record->where('uri', '=', '/')->where('company_id', '=', $index_page->company_id)->
                        update('cms_pages', ['lang' => $lang->value ?? 'en_us'], ['lang']);
                }
            }

            // Upgrade to v3.0.0
            if (version_compare($current_version, '3.0.0', '<')) {
                // Add "content_type" column to the cms_pages table
                $this->Record->setField('content_type', ['type'=>'enum', 'size'=>"'text','wysiwyg','md'"])->alter('cms_pages');
            }

            // Upgrade to v3.0.4, v4.0.2, or v4.1.1. The version is checked for each company, as they may differ
            $this->addStaffPermissions();
        }
    }

    /**
     * Sets the initial access to the CMS admin area for the staff groups of every company whose installed version
     * of this plugin predates the staff permission. Staff groups that may install plugins are allowed access, all
     * others are denied.
     *
     * The version stored for each company is used because the plugin manager only provides upgrade() with the version
     * of the instance the upgrade was started from. It updates the stored versions once upgrade() has completed.
     *
     * Staff groups that already have an ACL entry for the CMS admin area, whether allowed or denied, are skipped
     * so that access granted on install or set by an administrator is kept. This also makes it safe to run again,
     * e.g. after an interrupted upgrade, as only the staff groups without an entry are set.
     *
     * The ACL is checked rather than the permission because the plugin manager registers the plugin's permissions
     * before invoking upgrade(), so the permission existing does not indicate that access has been set. The ACL
     * ignores requests to allow or deny access if the staff group or permission alias is not known to it.
     */
    private function addStaffPermissions()
    {
        Loader::loadComponents($this, ['Acl', 'Record']);

        $staff_groups = $this->Record->select(['staff_groups.id', 'plugins.version'])->
            from('staff_groups')->
            innerJoin('plugins', 'plugins.company_id', '=', 'staff_groups.company_id', false)->
            where('plugins.dir', '=', 'cms')->
            fetchAll();

        foreach ($staff_groups as $staff_group) {
            if (!$this->predatesStaffPermission($staff_group->version)) {
                continue;
            }

            $aro = 'staff_group_' . $staff_group->id;

            // Keep any access that has already been set for this staff group
            if ($this->Acl->getAccessList($aro, 'cms.admin_main')) {
                continue;
            }

            // Explicitly deny access when not allowed, as is done when saving a staff group, so that the
            // staff group is known to have been set
            if ($this->Acl->check($aro, 'admin_company_plugins', 'install')) {
                $this->Acl->allow($aro, 'cms.admin_main', '*');
            } else {
                $this->Acl->deny($aro, 'cms.admin_main', '*');
            }
        }
    }

    /**
     * Determines whether the given version of this plugin predates the staff permission
     *
     * Each release line introduced the staff permission in its own version: v3.0.4, v4.0.2, and v4.1.1
     *
     * @param string $version The version of this plugin to check
     * @return bool True if the version does not include the staff permission, false otherwise
     */
    private function predatesStaffPermission($version)
    {
        return version_compare($version, '3.0.4', '<')
            || (version_compare($version, '4.0', '>=') && version_compare($version, '4.0.2', '<'))
            || (version_compare($version, '4.1', '>=') && version_compare($version, '4.1.1', '<'));
    }

    /**
     * Performs any necessary cleanup actions
     *
     * @param int $plugin_id The ID of the plugin being uninstalled
     * @param bool $last_instance True if $plugin_id is the last instance
     * across all companies for this plugin, false otherwise
     */
    public function uninstall($plugin_id, $last_instance)
    {
        if (!isset($this->Record)) {
            Loader::loadComponents($this, ['Input', 'Record']);
        }

        // Remove all tables *IFF* no other company in the system is using this plugin
        if ($last_instance) {
            try {
                $this->Record->drop('cms_pages', true);
            } catch (Exception $e) {
                // Error dropping... no permission?
                $this->Input->setErrors(['db'=> ['create'=>$e->getMessage()]]);
                return;
            }
        }

        // Remove staff access to this plugin
        try {
            $this->removeStaffPermissions($plugin_id);
        } catch (Exception $e) {
            // Error removing... no permission?
            $this->Input->setErrors(['db'=> ['create'=>$e->getMessage()]]);
            return;
        }
    }

    /**
     * Removes all access to the CMS admin area from the staff groups of the company the given plugin belongs to,
     * so that access from a previous installation is not carried over to a new one
     *
     * @param int $plugin_id The ID of the plugin being installed or uninstalled
     */
    private function removeStaffPermissions($plugin_id)
    {
        Loader::loadComponents($this, ['Acl', 'Record']);

        $staff_groups = $this->Record->select(['staff_groups.id'])->
            from('staff_groups')->
            innerJoin('plugins', 'plugins.company_id', '=', 'staff_groups.company_id', false)->
            where('plugins.id', '=', $plugin_id)->
            fetchAll();

        foreach ($staff_groups as $staff_group) {
            $this->Acl->removeAcl('staff_group_' . $staff_group->id, 'cms.admin_main');
        }
    }

    /**
     * Returns all actions to be configured for this widget
     * (invoked after install() or upgrade(), overwrites all existing actions)
     *
     * @return array A numerically indexed array containing:
     *  - action The action to register for
     *  - uri The URI to be invoked for the given action
     *  - name The name to represent the action (can be language definition)
     */
    public function getActions()
    {
        return [
            // CMS
            [
                'action' => 'nav_secondary_staff',
                'uri' => 'plugin/cms/admin_main/index/',
                'name' => 'CmsPlugin.nav_secondary_staff.index',
                'options' => ['parent' => 'tools/']
            ]
        ];
    }

    /**
     * Returns all permissions to be configured for this plugin (invoked after install(), before
     *  upgrade(), and after uninstall(), overwrites all existing permissions)
     *
     * @return array A numerically indexed array containing:
     *
     *  - group_alias The alias of the permission group this permission belongs to
     *  - name The name of this permission
     *  - alias The ACO alias for this permission (i.e. the Class name to apply to)
     *  - action The action this ACO may control (i.e. the Method name of the alias to control access for)
     */
    public function getPermissions()
    {
        return [
            [
                'group_alias' => 'admin_tools',
                'name' => Language::_('CmsPlugin.permission.admin_main', true),
                'alias' => 'cms.admin_main',
                'action' => '*'
            ]
        ];
    }
}
