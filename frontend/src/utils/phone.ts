/**
 * Philippine mobile numbers in the 11-digit local form 09XXXXXXXXX.
 * Mirrors App\Support\PhoneNumber in Laravel; the server remains the authority.
 */
export function normalizePhilippineMobile(value: string): string | null {
  let digits = value.trim().replace(/[\s\-().]/g, '')

  if (digits.startsWith('+63')) digits = '0' + digits.slice(3)
  else if (digits.startsWith('63') && digits.length === 12) digits = '0' + digits.slice(2)
  else if (digits.startsWith('9') && digits.length === 10) digits = '0' + digits

  return /^09\d{9}$/.test(digits) ? digits : null
}
