<?php

declare(strict_types=1);

namespace Mcp\Repositories;

use Atro\Core\Templates\Repositories\Base;
use Espo\ORM\Entity;

class McpClient extends Base
{
    protected function beforeSave(Entity $entity, array $options = [])
    {
        if ($entity->isNew() && empty($entity->get('clientId'))) {
            $entity->set('clientId', 'mcp-' . bin2hex(random_bytes(12)));
        }
        parent::beforeSave($entity, $options);
    }

    /** Removing a client disconnects everyone who signed in through it. */
    protected function afterRemove(Entity $entity, array $options = [])
    {
        parent::afterRemove($entity, $options);

        $connections = $this->getEntityManager()->getRepository('McpConnection')
            ->where(['mcpClientId' => $entity->id])->find();
        foreach ($connections as $connection) {
            $this->getEntityManager()->removeEntity($connection);
        }
    }
}
