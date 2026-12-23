/** How fast a company usually answers applicants; null until it has answered enough of them. */
export function replyTime(days) {
    if (!days) return 'No reply history yet';
    return days === 1 ? 'Usually replies within a day' : `Usually replies in ${days} days`;
}
