import { api, postCashPayout } from '@/lib/http';

const unwrap = (r) => r.data.data;

/** HR: staff, salary structures, attendance, shifts and payroll. */
export const HrApi = {
    employees: (params) => api.get('/v1/hr/employees', { params }).then(unwrap),
    employeeFormMeta: () => api.get('/v1/hr/employees/form-meta').then(unwrap),
    assignableUsers: (id) => api.get(`/v1/hr/employees/${id}/assignable-users`).then(unwrap),
    assignUser: (id, p) => api.post(`/v1/hr/employees/${id}/user`, p).then((r) => r.data),
    employee: (id) => api.get(`/v1/hr/employees/${id}`).then(unwrap),
    createEmployee: (p) => api.post('/v1/hr/employees', p).then(unwrap),
    updateEmployee: (id, p) => api.put(`/v1/hr/employees/${id}`, p).then(unwrap),
    retireEmployee: (id) => api.delete(`/v1/hr/employees/${id}`),
    activateEmployee: (id) => api.post(`/v1/hr/employees/${id}/activate`).then(unwrap),
    addSalary: (id, p) => api.post(`/v1/hr/employees/${id}/salary`, p).then(unwrap),
    addAdvance: (id, p) => api.post(`/v1/hr/employees/${id}/advances`, p).then(unwrap),

    // Salary components: the catalogue, and who gets which.
    salaryComponents: (params) => api.get('/v1/hr/salary-components', { params }).then((r) => r.data),
    createSalaryComponent: (p) => api.post('/v1/hr/salary-components', p).then(unwrap),
    updateSalaryComponent: (id, p) => api.put(`/v1/hr/salary-components/${id}`, p).then(unwrap),
    deleteSalaryComponent: (id) => api.delete(`/v1/hr/salary-components/${id}`).then((r) => r.data),
    componentAssignees: (id) => api.get(`/v1/hr/salary-components/${id}/assignees`).then(unwrap),
    assignComponentToMany: (id, p) => api.post(`/v1/hr/salary-components/${id}/assign`, p).then((r) => r.data),
    employeeComponents: (id) => api.get(`/v1/hr/employees/${id}/components`).then((r) => r.data),
    assignComponent: (id, p) => api.post(`/v1/hr/employees/${id}/components`, p).then(unwrap),
    updateAssignment: (id, p) => api.put(`/v1/hr/salary-assignments/${id}`, p).then(unwrap),
    removeAssignment: (id) => api.delete(`/v1/hr/salary-assignments/${id}`),

    // Advances and loans. Payroll recovers them; these only issue and settle.
    advances: (params) => api.get('/v1/hr/advances', { params }).then((r) => r.data),
    advance: (id) => api.get(`/v1/hr/advances/${id}`).then(unwrap),
    createAdvance: (p) => postCashPayout('/v1/hr/advances', p).then(unwrap),
    repayAdvance: (id, p) => api.post(`/v1/hr/advances/${id}/repay`, p).then((r) => r.data),
    writeOffAdvance: (id, p) => api.post(`/v1/hr/advances/${id}/write-off`, p).then((r) => r.data),
    deleteAdvance: (id) => api.delete(`/v1/hr/advances/${id}`),
    addDeduction: (id, p) => api.post(`/v1/hr/employees/${id}/deductions`, p).then(unwrap),

    attendance: (params) => api.get('/v1/hr/attendance', { params }).then((r) => r.data),
    attendanceRecord: (id) => api.get(`/v1/hr/attendance/${id}`).then(unwrap),
    updateAttendance: (id, p) => api.put(`/v1/hr/attendance/${id}`, p).then(unwrap),
    deleteAttendance: (id) => api.delete(`/v1/hr/attendance/${id}`),
    attendanceExisting: (params) => api.get('/v1/hr/attendance/existing', { params }).then(unwrap),
    clockIn: (p) => api.post('/v1/hr/attendance/clock-in', p).then((r) => r.data),
    clockOut: (p) => api.post('/v1/hr/attendance/clock-out', p).then((r) => r.data),
    bulkAttendance: (p) => api.post('/v1/hr/attendance/bulk', p).then((r) => r.data),
    attendanceReport: (params) => api.get('/v1/hr/attendance/report', { params }).then((r) => r.data),
    employeeAttendance: (id, params) => api.get(`/v1/hr/attendance/employee/${id}`, { params }).then((r) => r.data),
    attendanceSettings: () => api.get('/v1/hr/attendance/settings').then(unwrap),
    saveAttendanceSettings: (p) => api.put('/v1/hr/attendance/settings', p).then((r) => r.data),
    shifts: (params) => api.get('/v1/hr/shifts', { params }).then(unwrap),
    createShift: (p) => api.post('/v1/hr/shifts', p).then(unwrap),
    updateShift: (id, p) => api.put(`/v1/hr/shifts/${id}`, p).then(unwrap),
    deleteShift: (id) => api.delete(`/v1/hr/shifts/${id}`),
    roster: (params) => api.get('/v1/hr/roster', { params }).then(unwrap),
    assignShift: (p) => api.post('/v1/hr/roster', p).then(unwrap),
    clearRosterDay: (p) => api.delete('/v1/hr/roster', { params: p }),
    copyRosterWeek: (p) => api.post('/v1/hr/roster/copy-week', p),

    payrollRuns: (params) => api.get('/v1/hr/payroll', { params }).then((r) => r.data),
    payrollRun: (id) => api.get(`/v1/hr/payroll/${id}`).then(unwrap),
    payrollCandidates: (params) => api.get('/v1/hr/payroll/candidates', { params }).then((r) => r.data),
    createPayroll: (p) => api.post('/v1/hr/payroll', p).then(unwrap),
    updatePayroll: (id, p) => api.put(`/v1/hr/payroll/${id}`, p).then(unwrap),
    recalculatePayroll: (id) => api.post(`/v1/hr/payroll/${id}/recalculate`).then(unwrap),
    approvePayroll: (id) => api.post(`/v1/hr/payroll/${id}/approve`).then(unwrap),
    cancelPayroll: (id) => api.post(`/v1/hr/payroll/${id}/cancel`).then(unwrap),
    markPayrollPaid: (id, p) => postCashPayout(`/v1/hr/payroll/${id}/paid`, p).then(unwrap),
    deletePayroll: (id) => api.delete(`/v1/hr/payroll/${id}`),
    payslip: (runId, lineId) => api.get(`/v1/hr/payroll/${runId}/payslip/${lineId}`).then(unwrap),
    payrollSettings: () => api.get('/v1/hr/payroll/settings').then(unwrap),
    savePayrollSettings: (p) => api.put('/v1/hr/payroll/settings', p).then((r) => r.data),

    // Written by deliveries, orders and shifts — read and delete only.
    commissionSummary: (params) => api.get('/v1/hr/commissions/summary', { params }).then((r) => r.data),
    commissions: (params) => api.get('/v1/hr/commissions', { params }).then((r) => r.data),
    deleteCommission: (id) => api.delete(`/v1/hr/commissions/${id}`),
};

/** Accounting: expenses, chart of accounts and the journal. */
export const AccountingApi = {
    categories: () => api.get('/v1/accounting/expense-categories').then((r) => r.data),
    createCategory: (p) => api.post('/v1/accounting/expense-categories', p).then(unwrap),
    updateCategory: (id, p) => api.put(`/v1/accounting/expense-categories/${id}`, p).then(unwrap),

    expenses: (params) => api.get('/v1/accounting/expenses', { params }).then((r) => r.data),
    createExpense: (p) => postCashPayout('/v1/accounting/expenses', p).then(unwrap),
    // Credit expenses are unpaid drafts: editable/deletable until settled.
    updateExpense: (id, p) => api.put(`/v1/accounting/expenses/${id}`, p).then(unwrap),
    deleteExpense: (id) => api.delete(`/v1/accounting/expenses/${id}`),
    payExpense: (id, p, config = {}) => postCashPayout(`/v1/accounting/expenses/${id}/pay`, p, config).then(unwrap),

    accounts: (params) => api.get('/v1/accounting/accounts', { params }).then((r) => r.data),
    account: (id) => api.get(`/v1/accounting/accounts/${id}`).then(unwrap),
    createAccount: (p) => api.post('/v1/accounting/accounts', p).then(unwrap),
    updateAccount: (id, p) => api.put(`/v1/accounting/accounts/${id}`, p).then(unwrap),
    deleteAccount: (id) => api.delete(`/v1/accounting/accounts/${id}`).then((r) => r.data),
    journal: (params) => api.get('/v1/accounting/journal', { params }).then((r) => r.data),
    postJournal: (p) => api.post('/v1/accounting/journal', p).then(unwrap),
    // Undo a posting: writes its mirror image, never edits the original.
    reverseJournal: (reference, p) => api.post(`/v1/accounting/journal/${reference}/reverse`, p).then(unwrap),
    trialBalance: (params) => api.get('/v1/accounting/trial-balance', { params }).then((r) => r.data),

    // Financial statements (inventory-pos report set).
    generalLedgerReport: (params) => api.get('/v1/accounting/reports/general-ledger', { params }).then((r) => r.data),
    trialBalanceReport: (params) => api.get('/v1/accounting/reports/trial-balance', { params }).then(unwrap),
    profitLossReport: (params) => api.get('/v1/accounting/reports/profit-loss', { params }).then(unwrap),
    balanceSheetReport: (params) => api.get('/v1/accounting/reports/balance-sheet', { params }).then(unwrap),
    cashFlowReport: (params) => api.get('/v1/accounting/reports/cash-flow', { params }).then(unwrap),

    // Owner capital — investments and withdrawals.
    capital: () => api.get('/v1/accounting/capital').then(unwrap),
    investCapital: (p) => api.post('/v1/accounting/capital/invest', p).then(unwrap),
    withdrawCapital: (p) => api.post('/v1/accounting/capital/withdraw', p).then(unwrap),

    // Opening-balance worksheet (draft -> finalize -> locked).
    capitalOpening: () => api.get('/v1/accounting/capital/opening').then(unwrap),
    saveOpening: (p) => api.post('/v1/accounting/capital/opening/save', p).then(unwrap),
    finalizeOpening: (p) => api.post('/v1/accounting/capital/opening/finalize', p).then(unwrap),
};

/**
 * The report suite. Every report returns the same envelope — rows plus
 * meta.columns — so one screen renders all of them.
 */
export const ReportSuiteApi = {
    catalogue: () => api.get('/v1/report-suite').then((r) => r.data),
    run: (report, params) => api.get(`/v1/report-suite/${report}`, { params }).then((r) => r.data),
    /**
     * CSV download. Built as a plain URL with the bearer token appended is not
     * possible (the API is token-authenticated), so the file is fetched as a
     * blob and handed to the browser.
     */
    async download(report, params) {
        const res = await api.get(`/v1/report-suite/${report}`, {
            params: { ...params, export: 'csv' },
            responseType: 'blob',
        });

        const url = URL.createObjectURL(new Blob([res.data], { type: 'text/csv;charset=utf-8' }));
        const link = document.createElement('a');
        link.href = url;
        link.download = `${report}_${params.from}_to_${params.to}.csv`;
        document.body.appendChild(link);
        link.click();
        link.remove();
        URL.revokeObjectURL(url);
    },
};

export const ATTENDANCE_STATUSES = {
    present: 'Present',
    late: 'Late',
    half_day: 'Half day',
    absent: 'Absent',
    leave: 'On leave',
    day_off: 'Day off',
    incomplete: 'Incomplete',
};

/** Badge class per attendance status. */
export const ATTENDANCE_BADGES = {
    present: 'badge-success',
    late: 'badge-warning',
    half_day: 'badge-warning',
    absent: 'badge-danger',
    leave: 'badge bg-sky-100 text-sky-700 border-sky-200',
    day_off: 'badge-outline',
    incomplete: 'badge bg-violet-100 text-violet-700 border-violet-200',
};

/** 125 → "2h 05m"; 0 → "—" */
export function minutesLabel(minutes) {
    const m = Math.round(Number(minutes || 0));
    if (!m) return '—';
    const h = Math.floor(m / 60);
    return h ? `${h}h ${String(m % 60).padStart(2, '0')}m` : `${m}m`;
}

/** "13:30" → "1:30 PM" */
export function time12(t) {
    if (!t) return '—';
    const [h, m] = t.split(':').map(Number);
    return `${h % 12 || 12}:${String(m).padStart(2, '0')} ${h >= 12 ? 'PM' : 'AM'}`;
}

export const PAY_TYPES = {
    monthly: 'Monthly',
    daily: 'Daily',
    hourly: 'Hourly',
};

// Mirrors SalaryStructure::salaryTypeOptions() and friends.
export const SALARY_TYPES = {
    fixed: 'Fixed salary',
    hybrid: 'Base + Commission',
    commission: 'Commission only',
};

/**
 * Mirrors CommissionRule::basisOptions(). The employee form takes these from
 * the server instead, so a new basis needs no frontend release; this copy is
 * for reading a ledger row back.
 */
export const COMMISSION_LEDGER_BASIS = {
    delivery: 'Per delivery',
    order: 'Per order',
    shift_sales: 'Shift sales',
    category_sales: 'Category sales',
    monthly_target: 'Monthly target',
};

/** Mirrors SalaryComponent::typeLabels() and EmployeeSalaryComponent::calcLabels(). */
export const COMPONENT_TYPES = {
    earning: 'Earning',
    deduction: 'Deduction',
};

export const COMPONENT_CALC_TYPES = {
    fixed: 'Fixed amount',
    percentage: 'Percentage of base pay',
};

/** Mirrors Advance::kindLabels() and the status column. */
export const ADVANCE_KINDS = {
    advance: 'Advance',
    loan: 'Loan',
};

export const ADVANCE_STATUSES = {
    outstanding: { label: 'Outstanding', chip: 'badge-warning' },
    recovered: { label: 'Recovered', chip: 'badge-success' },
    written_off: { label: 'Written off', chip: 'badge-danger' },
};

export const PAYROLL_STATUSES = {
    draft: { label: 'Draft', chip: 'badge-warning' },
    // Runs approved before the rename still read `posted`.
    approved: { label: 'Approved', chip: 'badge-info' },
    posted: { label: 'Approved', chip: 'badge-info' },
    paid: { label: 'Paid', chip: 'badge-success' },
    cancelled: { label: 'Cancelled', chip: 'badge-danger' },
};

/** What a commission row was earned on — mirrors Commission::basisLabels(). */
export const COMMISSION_STATUSES = {
    pending: { label: 'Pending', chip: 'badge-warning' },
    paid: { label: 'Paid', chip: 'badge-success' },
};
