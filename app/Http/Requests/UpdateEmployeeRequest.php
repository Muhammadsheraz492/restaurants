<?php

namespace App\Http\Requests;

/**
 * Editing an employee takes the same fields as hiring one; only the email
 * uniqueness check has to ignore the employee's own row.
 *
 * Note the edit still corrects the CURRENT salary structure in place. A proper
 * raise — a new effective-dated structure closing the old one — is a later
 * phase of the salary flow.
 */
class UpdateEmployeeRequest extends StoreEmployeeRequest
{
    protected function employeeId(): ?int
    {
        return $this->route('employee')?->id;
    }
}
