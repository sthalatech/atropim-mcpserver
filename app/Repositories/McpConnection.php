<?php

declare(strict_types=1);

namespace Mcp\Repositories;

use Atro\Core\Templates\Repositories\Base;
use Espo\ORM\Entity;

class McpConnection extends Base
{
    /**
     * Revoking a connection (deleting it) ends the AtroPIM session behind it and voids its tokens at once.
     * Records are soft-deleted, so the hashes are cleared too.
     */
    protected function afterRemove(Entity $entity, array $options = [])
    {
        parent::afterRemove($entity, $options);

        $conn = $this->getConnection();
        $conn->createQueryBuilder()
            ->update('mcp_connection')
            ->set('access_hash', ':null')->set('refresh_hash', ':null')->set('code_hash', ':null')
            ->where('id = :id')
            ->setParameter('null', null)->setParameter('id', $entity->id)
            ->executeStatement();

        $tokenId = $conn->createQueryBuilder()
            ->select('auth_token_id')->from('mcp_connection')->where('id = :id')
            ->setParameter('id', $entity->id)->fetchOne();
        if ($tokenId) {
            $conn->createQueryBuilder()->delete('auth_token')->where('id = :id')
                ->setParameter('id', $tokenId)->executeStatement();
        }
    }
}
