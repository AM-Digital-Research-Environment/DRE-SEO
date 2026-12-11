<?php
declare(strict_types=1);

namespace DRESeo\Form;

use DRESeo\Service\LandingPages;
use DRESeo\Service\ProjectResolver;
use DRESeo\Service\SiteScope;
use Omeka\Form\Element\Asset as AssetElement;
use Omeka\Form\SiteSettingsForm;
use Omeka\Settings\SiteSettings;

/**
 * The module's group on Sites → {site} → Settings: per-site indexing,
 * sitemap inclusion, identity (description, share image, Twitter handle,
 * publisher, access statement), project item-set redirect switch and
 * breadcrumb landing pages. Core's site settings form stores every element
 * under its name, and {@see SETTINGS} lists every key for uninstall cleanup.
 */
final class SiteSettingsElements
{
    /** Every per-site setting key this module writes (deleted on uninstall). */
    public const SETTINGS = [
        'dre_seo_pages',
        ProjectResolver::REDIRECT_SETTING,
        LandingPages::SETTING,
        SiteScope::SETTING_NOINDEX,
        SiteScope::SETTING_SITEMAP_INCLUDE,
        SiteScope::SETTING_DESCRIPTION,
        SiteScope::SETTING_SHARE_IMAGE,
        SiteScope::SETTING_TWITTER,
        SiteScope::SETTING_PUBLISHER_NAME,
        SiteScope::SETTING_PUBLISHER_URL,
        SiteScope::SETTING_ACCESS_STATEMENT,
    ];

    /**
     * @param SiteSettings $siteSettings targeted by core at the site being edited
     * @param array<int,string> $landingDefaults item set id => page slug, the
     *   shipped breadcrumb landing pages the textarea shows as its placeholder
     */
    public function __construct(
        private readonly SiteSettings $siteSettings,
        private readonly array $landingDefaults = [],
    ) {
    }

    public function addTo(SiteSettingsForm $form): void
    {
        $groups = (array) ($form->getOption('element_groups') ?? []);
        $groups['dre_seo'] = 'SEO'; // @translate
        $form->setOption('element_groups', $groups);

        $noindex = $this->siteSettings->get(SiteScope::SETTING_NOINDEX);
        $form->add([
            'name'    => SiteScope::SETTING_NOINDEX,
            'type'    => 'checkbox',
            'options' => [
                'element_group' => 'dre_seo',
                'label' => 'Discourage search engines from indexing this site', // @translate
                'info'  => 'Marks every page of this site noindex, nofollow and leaves it out of sitemaps, robots.txt and IndexNow without affecting other sites on the installation.', // @translate
            ],
            'attributes' => [
                'id'    => SiteScope::SETTING_NOINDEX,
                'value' => in_array($noindex, ['1', 1, true], true) ? '1' : '0',
            ],
        ]);

        $sitemapInclude = $this->siteSettings->get(SiteScope::SETTING_SITEMAP_INCLUDE);
        $form->add([
            'name'    => SiteScope::SETTING_SITEMAP_INCLUDE,
            'type'    => 'select',
            'options' => [
                'element_group' => 'dre_seo',
                'label' => 'Sitemap and IndexNow', // @translate
                'info'  => 'Whether this site has its own sitemap, a Sitemap line in robots.txt and IndexNow pings when public and not noindex. Default follows the module configuration (the default site only unless dre_seo.sitemap.sites lists others).', // @translate
                'value_options' => [
                    ''  => 'Default (module configuration)', // @translate
                    '1' => 'Include this site', // @translate
                    '0' => 'Exclude this site', // @translate
                ],
            ],
            'attributes' => [
                'id'    => SiteScope::SETTING_SITEMAP_INCLUDE,
                'value' => is_scalar($sitemapInclude) ? (string) $sitemapInclude : '',
            ],
        ]);

        $form->add([
            'name'    => SiteScope::SETTING_DESCRIPTION,
            'type'    => 'textarea',
            'options' => [
                'element_group' => 'dre_seo',
                'label' => 'Default meta description', // @translate
                'info'  => 'Fallback description for pages of this site without their own description. Blank: uses the site summary, then the global default description.', // @translate
            ],
            'attributes' => [
                'id'    => SiteScope::SETTING_DESCRIPTION,
                'rows'  => 3,
                'value' => (string) ($this->siteSettings->get(SiteScope::SETTING_DESCRIPTION) ?? ''),
            ],
        ]);

        $form->add([
            'name'    => SiteScope::SETTING_SHARE_IMAGE,
            'type'    => AssetElement::class,
            'options' => [
                'element_group' => 'dre_seo',
                'label' => 'Default share image', // @translate
                'info'  => 'Open Graph and social-card fallback image for pages of this site without a media image. Blank: falls back to the global share image.', // @translate
            ],
            'attributes' => [
                'id'    => SiteScope::SETTING_SHARE_IMAGE,
                'value' => $this->siteSettings->get(SiteScope::SETTING_SHARE_IMAGE),
            ],
        ]);

        $form->add([
            'name'    => SiteScope::SETTING_TWITTER,
            'type'    => 'text',
            'options' => [
                'element_group' => 'dre_seo',
                'label' => 'Twitter / X handle', // @translate
                'info'  => 'Emitted as twitter:site on this site’s pages. Blank inherits the global handle; write “none” to omit twitter:site on this site.', // @translate
            ],
            'attributes' => [
                'id'          => SiteScope::SETTING_TWITTER,
                'placeholder' => '@handle or none',
                'value'       => (string) ($this->siteSettings->get(SiteScope::SETTING_TWITTER) ?? ''),
            ],
        ]);

        $form->add([
            'name'    => SiteScope::SETTING_PUBLISHER_NAME,
            'type'    => 'text',
            'options' => [
                'element_group' => 'dre_seo',
                'label' => 'Publisher name', // @translate
                'info'  => 'Organisation named as the publisher in this site’s WebSite JSON-LD and entry citations. Blank falls back to the module default.', // @translate
            ],
            'attributes' => [
                'id'    => SiteScope::SETTING_PUBLISHER_NAME,
                'value' => (string) ($this->siteSettings->get(SiteScope::SETTING_PUBLISHER_NAME) ?? ''),
            ],
        ]);

        $form->add([
            'name'    => SiteScope::SETTING_PUBLISHER_URL,
            'type'    => 'url',
            'options' => [
                'element_group' => 'dre_seo',
                'label' => 'Publisher URL', // @translate
                'info'  => 'Homepage URL of the publisher organisation in this site’s WebSite JSON-LD.', // @translate
            ],
            'attributes' => [
                'id'    => SiteScope::SETTING_PUBLISHER_URL,
                'value' => (string) ($this->siteSettings->get(SiteScope::SETTING_PUBLISHER_URL) ?? ''),
            ],
        ]);

        $form->add([
            'name'    => SiteScope::SETTING_ACCESS_STATEMENT,
            'type'    => 'textarea',
            'options' => [
                'element_group' => 'dre_seo',
                'label' => 'Research-item access statement', // @translate
                'info'  => 'Appended to conditionsOfAccess in research-item JSON-LD on this site. Blank inherits the global access statement.', // @translate
            ],
            'attributes' => [
                'id'    => SiteScope::SETTING_ACCESS_STATEMENT,
                'rows'  => 2,
                'value' => (string) ($this->siteSettings->get(SiteScope::SETTING_ACCESS_STATEMENT) ?? ''),
            ],
        ]);

        $redirect = $this->siteSettings->get(ProjectResolver::REDIRECT_SETTING);
        $form->add([
            'name'    => ProjectResolver::REDIRECT_SETTING,
            'type'    => 'checkbox',
            'options' => [
                'element_group' => 'dre_seo',
                'label' => 'Redirect a project’s item set page to the project', // @translate
                'info'  => 'A research project is both an item and the item set of its collection. When on, the item set’s page answers with a permanent redirect (301) to the project item, which is then the project’s one page in search engines and the sitemap. An item set is a project’s when its “Is Part Of” links to the public project item, or the public project item has the same dre:id.', // @translate
            ],
            'attributes' => [
                'id'    => ProjectResolver::REDIRECT_SETTING,
                // On unless switched off.
                'value' => in_array($redirect, [null, '', '1', 1, true], true) ? '1' : '0',
            ],
        ]);
        $form->add([
            'name'    => LandingPages::SETTING,
            'type'    => 'textarea',
            'options' => [
                'element_group' => 'dre_seo',
                'label' => 'Breadcrumb landing pages', // @translate
                'info'  => 'The page that presents each item set’s records, named in the breadcrumb between the home page and the record: one “item set id = page slug” per line. A line replaces the module’s default for that item set, and “id =” with no slug removes it. A page that does not exist or is private is skipped. Blank: the defaults shown.', // @translate
            ],
            'attributes' => [
                'id'          => LandingPages::SETTING,
                'rows'        => 8,
                'placeholder' => LandingPages::format($this->landingDefaults),
                'value'       => (string) ($this->siteSettings->get(LandingPages::SETTING) ?? ''),
            ],
        ]);
    }

    /** The filters for the elements above: all optional, landing pages checked line by line. */
    public static function addFilters(object $inputFilter): void
    {
        $optional = [
            SiteScope::SETTING_NOINDEX,
            SiteScope::SETTING_SITEMAP_INCLUDE,
            SiteScope::SETTING_DESCRIPTION,
            SiteScope::SETTING_SHARE_IMAGE,
            SiteScope::SETTING_TWITTER,
            SiteScope::SETTING_PUBLISHER_NAME,
            SiteScope::SETTING_PUBLISHER_URL,
            SiteScope::SETTING_ACCESS_STATEMENT,
            ProjectResolver::REDIRECT_SETTING,
        ];
        foreach ($optional as $name) {
            $inputFilter->add(['name' => $name, 'required' => false]);
        }
        $inputFilter->add([
            'name'       => LandingPages::SETTING,
            'required'   => false,
            'filters'    => [['name' => 'StringTrim']],
            'validators' => [[
                'name'    => 'Callback',
                'options' => [
                    'callback' => static fn ($value): bool => LandingPages::invalidLines((string) $value) === [],
                    'messages' => [
                        'callbackValue' => 'Write one “item set id = page slug” per line, for example “29918 = publications”.', // @translate
                    ],
                ],
            ]],
        ]);
    }
}
