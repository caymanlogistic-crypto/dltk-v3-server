<?php
declare(strict_types=1);

final class WorkspaceTripExpenseAttempts {
    private static ?array $rejection = null;

    public static function check(int $tableId,int $recordId,array $actor,string $request,array $values,string $expense,?array &$rule=null,int $clientId=0): bool {
        try {
            return workspace_margin_rule_check_expense($tableId,$values,$expense,$rule,$clientId);
        } catch (ApiError $error) {
            $amount=workspace_trip_amount_minor($expense);
            if ($error->publicCode==='margin_rule_rejected' && $amount!==null) {
                self::$rejection=[$actor['id'],$actor['name'],$request,$amount,$recordId,$tableId];
            }
            throw $error;
        }
    }

    public static function saveRejection(): void {
        if (self::$rejection===null) return;
        $event=self::$rejection;
        self::$rejection=null;
        try {
            // The edit has rolled back. Select only trips that still exist, since a paste can create a temporary record.
            wquery('INSERT INTO workspace_trip_expense_attempts(record_id,actor_id,actor_name,request_id,expense_minor)
                SELECT id,?,?,?,? FROM records WHERE id=? AND table_id=?',$event);
        } catch (PDOException $error) {
            if (($error->errorInfo[1]??null)!==1062) log_workspace_failure($error);
        } catch (Throwable $error) {
            log_workspace_failure($error);
        }
    }
}
