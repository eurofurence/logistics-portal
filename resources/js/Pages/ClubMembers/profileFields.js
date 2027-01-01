export const profileFields = {
    sona_name: { required: true, autocomplete: 'nickname' },
    first_name: { autocomplete: 'given-name' },
    last_name: { autocomplete: 'family-name' },
    street_address: { autocomplete: 'street-address' },
    postal_code: { autocomplete: 'postal-code' },
    city: { autocomplete: 'address-level2' },
    country: { autocomplete: 'country' },
    phone: { type: 'tel', autocomplete: 'tel' },
    birth_date: { type: 'date', autocomplete: 'bday' },
}

export function profileValues(profile = {}) {
    return Object.fromEntries(Object.keys(profileFields).map((field) => [field, profile[field] ?? '']))
}
