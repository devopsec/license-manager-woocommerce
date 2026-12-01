<?php

namespace LicenseManagerForWooCommerce\Repositories\Resources;

use LicenseManagerForWooCommerce\Abstracts\ResourceRepository as AbstractResourceRepository;
use LicenseManagerForWooCommerce\Enums\ColumnType as ColumnTypeEnum;
use LicenseManagerForWooCommerce\Interfaces\ResourceRepository as ResourceRepositoryInterface;
use LicenseManagerForWooCommerce\Models\Resources\License as LicenseResourceModel;
use LicenseManagerForWooCommerce\Repositories\Resources\LicenseMeta as LicenseMetaResourceRepository;

defined('ABSPATH') || exit;

class License extends AbstractResourceRepository implements ResourceRepositoryInterface
{
    /**
     * @var string
     */
    const TABLE = 'lmfwc_licenses';

    /**
     * @var string
     */
    protected $tableMeta;

    /**
     * Country constructor.
     */
    public function __construct()
    {
        global $wpdb;

        $this->table      = $wpdb->prefix . self::TABLE;
        $this->tableMeta  = $wpdb->prefix . LicenseMetaResourceRepository::TABLE;
        $this->primaryKey = 'id';
        $this->model      = LicenseResourceModel::class;
        $this->mapping    = array(
            'order_id'            => ColumnTypeEnum::BIGINT,
            'product_id'          => ColumnTypeEnum::BIGINT,
            'user_id'             => ColumnTypeEnum::BIGINT,
            'license_key'         => ColumnTypeEnum::LONGTEXT,
            'hash'                => ColumnTypeEnum::LONGTEXT,
            'expires_at'          => ColumnTypeEnum::DATETIME,
            'valid_for'           => ColumnTypeEnum::INT,
            'source'              => ColumnTypeEnum::TINYINT,
            'status'              => ColumnTypeEnum::TINYINT,
            'times_activated'     => ColumnTypeEnum::INT,
            'times_activated_max' => ColumnTypeEnum::INT,
        );
    }

    /**
     * Loads the tags of the given licenses with a single query.
     *
     * @param LicenseResourceModel[] $licenses
     *
     * @return void
     */
    public function loadTags($licenses)
    {
        $tags = array();

        foreach ($licenses as $license) {
            $tags[$license->getId()] = array();
        }

        if (!$tags) {
            return;
        }

        $metaRows = LicenseMetaResourceRepository::instance()->findAllBy(
            array(
                'license_id' => array_keys($tags),
                'meta_key'   => 'license_tag'
            ),
            'meta_id'
        );

        foreach ($metaRows as $metaRow) {
            $tags[$metaRow->getLicenseId()][] = $metaRow->getMetaValue();
        }

        foreach ($licenses as $license) {
            $license->setTags($tags[$license->getId()]);
        }
    }
}
