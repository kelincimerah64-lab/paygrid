import { readFileSync } from 'node:fs';

/**
 * True when another tool (Co PayGrid, after the owner approved) asked this process to restart, by writing
 * {"requestedAt": "<ISO time>"} to the file. Requests older than this process are done already.
 */
export function restartRequested(file, startedAt) {
  try {
    return Date.parse(JSON.parse(readFileSync(file, 'utf8')).requestedAt) > startedAt.getTime();
  } catch {
    return false;
  }
}
