<?php

// SPDX-FileCopyrightText: 2018 Icinga GmbH <https://icinga.com>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Icinga\Module\Director\Web\Widget;

use Icinga\Module\Director\Db\Branch\Branch;
use ipl\Html\HtmlDocument;
use Icinga\Module\Director\Core\DeploymentApiInterface;
use Icinga\Module\Director\Db;
use Icinga\Module\Director\Forms\DeployConfigForm;
use Icinga\Module\Director\IcingaConfig\IcingaConfig;
use ipl\Html\Html;
use gipfl\IcingaWeb2\Link;
use ipl\I18n\Translation;
use gipfl\IcingaWeb2\Widget\NameValueTable;

class DeployedConfigInfoHeader extends HtmlDocument
{
    use Translation;

    /** @var IcingaConfig */
    protected $config;

    /** @var int */
    protected $deploymentId;

    /** @var Db */
    protected $db;

    /** @var DeploymentApiInterface */
    protected $api;

    /** @var Branch */
    protected $branch;

    /** @var bool */
    protected $showConfig = true;

    public function __construct(
        IcingaConfig $config,
        Db $db,
        DeploymentApiInterface $api,
        Branch $branch,
        $deploymentId = null
    ) {
        $this->config = $config;
        $this->db     = $db;
        $this->api    = $api;
        $this->branch = $branch;
        if ($deploymentId) {
            $this->deploymentId = (int) $deploymentId;
        }
    }

    /**
     * Hide the links that lead to config contents (activity, diff), for users
     * who may deploy but not see the rendered configuration
     */
    public function setShowConfig(bool $showConfig): self
    {
        $this->showConfig = $showConfig;

        return $this;
    }

    /**
     * @throws \Icinga\Exception\IcingaException
     * @throws \Zend_Form_Exception
     */
    protected function assemble()
    {
        $config = $this->config;
        if ($this->branch->isBranch()) {
            $deployForm = null;
        } else {
            $deployForm = DeployConfigForm::load()
                ->setDb($this->db)
                ->setApi($this->api)
                ->setChecksum($config->getHexChecksum())
                ->setDeploymentId($this->deploymentId)
                ->setAttrib('class', 'inline')
                ->handleRequest();
        }

        $actions = [$deployForm];
        if ($this->showConfig) {
            $actions[] = Html::tag('br');
            $actions[] = Link::create(
                $this->translate('Last related activity'),
                'director/config/activity',
                ['checksum' => $config->getLastActivityHexChecksum()],
                ['class' => 'icon-clock', 'data-base-target' => '_next']
            );
            $actions[] = Html::tag('br');
            $actions[] = Link::create(
                $this->translate('Diff with other config'),
                'director/config/diff',
                ['left' => $config->getHexChecksum()],
                ['class' => 'icon-flapping', 'data-base-target' => '_self']
            );
        }

        $links = new NameValueTable();
        $links->addNameValueRow($this->translate('Actions'), $actions)->addNameValueRow(
            $this->translate('Statistics'),
            sprintf(
                $this->translate('%d files rendered in %0.2fs'),
                count($config->getFiles()),
                $config->getDuration() / 1000
            )
        );

        $this->add($links);
    }
}
