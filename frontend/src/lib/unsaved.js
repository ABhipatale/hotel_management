// Dishes picked on the New order screen that were not sent yet. Set by NewOrder, read by the layout before something that is
// always on screen (the "KOT not printed" bar) takes the person to another page: one tap must not throw away a half-taken order.
let unsent = false
export const setUnsent = (v) => { unsent = !!v }
export const hasUnsent = () => unsent
