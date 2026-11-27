// Prints the SQL for the Data PayGrid database user. See "Data PayGrid" in the README.
import { grantStatements } from './data-schema.ts';

console.log(grantStatements(process.env.ANALYTICS_DB_NAME ?? 'paygrid', process.env.ANALYTICS_DB_PASSWORD ?? ''));
