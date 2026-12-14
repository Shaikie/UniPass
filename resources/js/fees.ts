export type FeeRule = { payer:'buyer'|'organizer'; basis_points:number; minimum_minor:number };
export type CheckoutQuote = { principal_minor:number; total_minor:number; fee_minor:number; net_minor:number; payer:FeeRule['payer'] };

export function quoteCheckout(principal: number, rule?: FeeRule): CheckoutQuote {
    principal = Number.isSafeInteger(principal) && principal > 0 ? principal : 0;
    const payer = rule?.payer ?? 'buyer';
    const fee = principal === 0 ? 0 : Math.min(principal, Math.max(Number(rule?.minimum_minor ?? 0), Math.floor((principal * Number(rule?.basis_points ?? 0) + 5000) / 10000)));
    return {
        principal_minor: principal,
        fee_minor: fee,
        total_minor: payer === 'buyer' ? principal + fee : principal,
        net_minor: payer === 'buyer' ? principal : principal - fee,
        payer,
    };
}
