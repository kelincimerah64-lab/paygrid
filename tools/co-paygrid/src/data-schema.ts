// The only tables and columns Data PayGrid can see. The same list writes the prompt and the database
// grants, so a column added here is both documented and readable, and anything else is refused by MariaDB.
// Left out on purpose: passwords, keys, tokens, contact details, bank accounts, customer references,
// gateway payloads, ticket text and sessions.
export const DATA_TABLES: Record<string, string[]> = {
  merchants: [
    'id', 'agent_id', 'name', 'merchant_group_name', 'merchant_type', 'engine_type', 'gateway', 'approval_status',
    'fee_menu', 'settlement_method', 'merchant_mdr_percent', 'base_mdr_percent', 'ma_fee_percent', 'agent_fee_percent',
    'toko_fee_percent', 'payin_fee_percent', 'disbursement_fee_fixed', 'disbursement_fee_percent', 'approved_at', 'created_at',
  ],
  agents: ['id', 'code', 'name', 'fee_menu', 'is_active', 'created_at'],
  topup_requests: [
    'id', 'merchant_id', 'gateway', 'data_source', 'channel', 'status', 'amount', 'net_amount', 'fee_amount',
    'is_processed', 'submitted_at', 'succeeded_at', 'expires_at',
  ],
  merchant_daily_metrics: [
    'merchant_id', 'agent_id', 'metric_date', 'gateway', 'data_source', 'trx_total', 'trx_success', 'trx_pending', 'trx_expired',
    'amount_success', 'amount_pending', 'amount_expired', 'net_success', 'fee_total', 'settled_total', 'ticket_total', 'updated_at',
  ],
  merchant_settlements: ['merchant_id', 'gateway', 'settlement_type', 'settlement_date', 'status', 'trx_count', 'total_amount', 'total_fee', 'net_amount', 'processed_at'],
  merchant_withdrawals: ['merchant_id', 'gateway', 'status', 'amount', 'net_amount', 'fee', 'bank_code', 'bank_name', 'gateway_created_at', 'gateway_completed_at'],
  merchant_gateway_balances: ['merchant_id', 'gateway', 'active_balance', 'pending_balance', 'synced_at'],
  merchant_tickets: ['merchant_id', 'department', 'category', 'status', 'approval_status', 'created_at', 'claimed_at', 'closed_at'],
  merchant_commission_reports: ['merchant_id', 'transaction_date', 'volume', 'rate_percent', 'commission_amount', 'report_date'],
};

export const schemaForPrompt = (): string =>
  Object.entries(DATA_TABLES).map(([table, columns]) => `- ${table}: ${columns.join(', ')}`).join('\n');

/** SQL that creates the database user. SELECT on the listed columns is its only privilege. */
export function grantStatements(database: string, password: string, user = 'paygrid_analytics'): string {
  if (!/^\w+$/.test(database) || !/^\w+$/.test(user) || !/^\w{20,}$/.test(password)) {
    throw new Error('Database, user and password must be letters and digits only; the password needs at least 20.');
  }
  const account = `'${user}'@'localhost'`;
  return [
    `CREATE USER IF NOT EXISTS ${account} IDENTIFIED BY '${password}';`,
    ...Object.entries(DATA_TABLES).map(([table, columns]) => `GRANT SELECT (${columns.join(', ')}) ON ${database}.${table} TO ${account};`),
    `ALTER USER ${account} WITH MAX_STATEMENT_TIME 15 MAX_USER_CONNECTIONS 2;`,
  ].join('\n');
}
