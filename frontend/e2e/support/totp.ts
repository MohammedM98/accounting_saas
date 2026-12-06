import { createHmac } from 'node:crypto';

// RFC 6238 TOTP as the backend checks it (TwoFactorService): HMAC-SHA1, 6 digits, a 30-second step.
// The test computes the code from the setup key S1-07 shows, as an authenticator app would.
export const STEP_SECONDS = 30;

/** The 30-second step counter of a moment given in milliseconds since the epoch. */
export function stepAt(ms: number = Date.now()): number {
  return Math.floor(ms / 1000 / STEP_SECONDS);
}

/** RFC 4648 base32, upper case; spaces and padding are ignored. */
function base32(key: string): Buffer {
  const alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
  let bits = '';
  for (const char of key.replace(/[\s=]/g, '').toUpperCase()) {
    const value = alphabet.indexOf(char);
    if (value < 0) throw new Error(`Not a base32 key: ${char}`);
    bits += value.toString(2).padStart(5, '0');
  }
  const bytes = bits.match(/.{8}/g) ?? [];
  return Buffer.from(bytes.map((byte) => parseInt(byte, 2)));
}

/** The 6-digit code of a time step (RFC 4226 over the step counter). */
export function totp(key: string, step: number = stepAt()): string {
  const counter = Buffer.alloc(8);
  counter.writeBigUInt64BE(BigInt(step));
  const hmac = createHmac('sha1', base32(key)).update(counter).digest();
  const offset = hmac[hmac.length - 1]! & 0x0f;
  const binary = hmac.readUInt32BE(offset) & 0x7fffffff;
  return String(binary % 1_000_000).padStart(6, '0');
}
