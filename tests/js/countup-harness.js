import { render } from 'react'; // the fake one from pages.test.mjs
import CountUp from '@/Components/CountUp';

export const run = end => render(CountUp, { end });
