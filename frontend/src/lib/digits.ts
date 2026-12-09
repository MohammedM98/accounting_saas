/** Arabic-Indic digits (٠–٩) and their Persian forms (۰–۹), as an Arabic keyboard types them, as 0–9; nothing else changes. */
export const westernDigits = (typed: string) => typed.replace(/[٠-٩۰-۹]/g, (digit) => String(digit.charCodeAt(0) & 0xf));
