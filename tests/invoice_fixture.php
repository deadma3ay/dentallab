<?php
declare(strict_types=1);

// Called immediately after inserting the temporary lab in a rollback-only fixture.
function fixtureInvoiceBank(PDO $db,string $lab): void {
    if (PHP_SAPI!=='cli'||!$db->inTransaction()) throw new RuntimeException('Expected an isolated fixture');
    query($db,'UPDATE labs SET bank_name=?,bik=?,bank_account=?,correspondent_account=? WHERE id=?',
        ['Учебный банк','000000000',str_repeat('0',19).'1',str_repeat('0',19).'2',$lab]);
}
