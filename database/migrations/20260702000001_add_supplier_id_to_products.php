<?php

use Phinx\Migration\AbstractMigration;

final class AddSupplierIdToProducts extends AbstractMigration
{
    public function change(): void
    {
        $table = $this->table('products');
        if (! $table->hasColumn('supplier_id')) {
            $table->addColumn('supplier_id', 'integer', ['null' => true, 'signed' => false])
                  ->addIndex(['supplier_id'])
                  ->update();
        }
    }
}
