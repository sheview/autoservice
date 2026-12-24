/**
 * The colour of a company for someone who works in several. By creation order (a ulid sorts by time),
 * so it does not depend on which company is open or on the order of the list.
 */
const COLORS = [
    { badge: 'bg-violet-600 text-white', dot: 'bg-violet-600' },
    { badge: 'bg-orange-700 text-white', dot: 'bg-orange-700' },
    { badge: 'bg-teal-700 text-white', dot: 'bg-teal-700' },
    { badge: 'bg-pink-700 text-white', dot: 'bg-pink-700' },
    { badge: 'bg-blue-700 text-white', dot: 'bg-blue-700' },
    { badge: 'bg-stone-700 text-white', dot: 'bg-stone-700' },
];

export const companyColor = (ulid: string, companies: { ulid: string }[]) => {
    const order = companies.map((company) => company.ulid).sort();
    return COLORS[Math.max(0, order.indexOf(ulid)) % COLORS.length];
};
