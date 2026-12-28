/**
 * The diagrams of the documentation, placed by hand on a sheet 720 wide, the width of the text.
 *
 * areas: [x, y, width, height, title]
 * cards: name: [x, y, width, height, icon or null, title, second line], the panel itself has the icon `nimisto`
 * lines: [points, label, options]; `main` marks the way of the data, `at` moves the label to a point of its own.
 *        Every part of a line has to be horizontal or vertical, and both ends have to touch a card, an area or a line.
 */
export default {
    'secondary-nameservers': {
        height: 356,
        areas: [[0, 0, 720, 128, 'Panel server'], [0, 228, 720, 128, 'Secondary nameservers, this script on each']],
        cards: {
            panel: [20, 44, 250, 64, 'nimisto', 'Nimisto panel', 'users, zones, records'],
            primary: [450, 44, 250, 64, 'server', 'PowerDNS', 'primary, holds every zone'],
            ns1: [20, 272, 216, 64, 'server', 'ns1.example.net', 'PowerDNS, secondary'],
            ns2: [252, 272, 216, 64, 'server', 'ns2.example.net', 'PowerDNS, secondary'],
            ns3: [484, 272, 216, 64, 'server', 'ns3.example.net', 'PowerDNS, secondary'],
        },
        lines: [
            [[[270, 76], [450, 76]], 'changes zones'],
            [[[145, 108], [145, 228]], 'creates zones, HTTPS port 8443', { at: [145, 178] }],
            [[[575, 108], [575, 228]], 'NOTIFY, then AXFR, port 53', { main: true, at: [575, 178] }],
        ],
    },
    'system-architecture': {
        height: 684,
        areas: [[0, 124, 720, 332, 'Panel server'], [0, 556, 720, 128, 'Nameservers on other machines, they answer the public']],
        cards: {
            browser: [0, 0, 232, 64, 'globe', 'Browser', 'dns.example.com'],
            clients: [244, 0, 232, 64, 'terminal', 'API, CLI, Terraform', 'api.dns.example.com/v1'],
            isp: [488, 0, 232, 64, 'window', 'ISPmanager', 'the same host, /dnsmgr'],
            nginx: [250, 148, 220, 64, 'lock', 'nginx', 'TLS, three host names'],
            php: [250, 252, 220, 64, 'nimisto', 'Nimisto panel', 'PHP, Symfony, cron'],
            redis: [20, 372, 180, 64, 'bolt', 'Redis', 'cache'],
            mysql: [270, 372, 180, 64, 'database', 'MySQL', 'two databases'],
            pdns: [520, 372, 180, 64, 'server', 'PowerDNS', 'primary'],
            ns1: [20, 600, 332, 64, 'server', 'ns1.example.net', 'PowerDNS, secondary'],
            ns2: [368, 600, 332, 64, 'server', 'ns2.example.net', 'PowerDNS, secondary'],
        },
        lines: [
            [[[116, 64], [116, 94], [360, 94]], '', { plain: true }],
            [[[604, 64], [604, 94], [360, 94]], '', { plain: true }],
            [[[360, 64], [360, 148]], ''],
            [[[360, 212], [360, 252]], ''],
            [[[250, 284], [110, 284], [110, 372]], ''],
            [[[360, 316], [360, 372]], 'users, settings'],
            [[[470, 284], [610, 284], [610, 372]], 'HTTP API', { main: true, at: [610, 332] }],
            [[[520, 404], [450, 404]], 'zones'],
            [[[610, 436], [610, 556]], 'NOTIFY, then AXFR', { main: true, at: [610, 506] }],
        ],
    },
    'code-layers': {
        height: 152,
        cards: {
            controller: [0, 44, 150, 64, null, 'Controller', 'reads the request'],
            service: [190, 44, 150, 64, null, 'Service', 'holds the rules', 'key'],
            repository: [380, 0, 150, 64, null, 'Repository', 'Doctrine DBAL'],
            client: [380, 88, 150, 64, null, 'PowerDnsClient', 'HTTP API'],
            mysql: [570, 0, 150, 64, 'database', 'MySQL', ''],
            pdns: [570, 88, 150, 64, 'server', 'PowerDNS', ''],
        },
        lines: [
            [[[150, 76], [190, 76]], '', { main: true }],
            [[[340, 76], [360, 76], [360, 32], [380, 32]], '', { main: true }],
            [[[340, 76], [360, 76], [360, 120], [380, 120]], '', { main: true }],
            [[[530, 32], [570, 32]], ''],
            [[[530, 120], [570, 120]], ''],
        ],
    },
    ispmanager: {
        height: 376,
        areas: [[320, 0, 400, 376, 'Nimisto']],
        cards: {
            isp: [0, 44, 180, 188, 'window', 'ISPmanager', 'primary'],
            panel: [340, 44, 360, 64, 'nimisto', 'Nimisto panel', 'api.dns.example.com/dnsmgr'],
            ns: [340, 168, 360, 64, 'server', 'Nameserver of the panel', 'fetches the zone'],
            others: [340, 292, 360, 64, 'server', 'Other nameservers of the group', 'answer the public too'],
        },
        lines: [
            [[[180, 76], [340, 76]], 'add, fetch again', { at: [250, 76] }],
            [[[180, 200], [340, 200]], 'zone transfer', { main: true, at: [250, 200] }],
            [[[520, 108], [520, 168]], 'creates the zone'],
            [[[520, 232], [520, 292]], 'zone transfer', { main: true }],
        ],
    },
    'webhook-delivery': {
        height: 220,
        cards: {
            services: [0, 0, 208, 64, null, 'Services', 'zones, records, DNSSEC …'],
            dispatch: [256, 0, 208, 64, null, 'WebhookService', 'dispatch()', 'key'],
            queue: [512, 0, 208, 64, 'database', 'Queue', 'webhook_deliveries'],
            worker: [512, 156, 208, 64, null, 'WebhookDeliveryService', 'processDeliveryQueue()', 'key'],
            receiver: [0, 156, 208, 64, 'globe', 'Your endpoint', 'HTTPS'],
        },
        lines: [
            [[[208, 32], [256, 32]], ''],
            [[[464, 32], [512, 32]], ''],
            [[[564, 64], [564, 156]], 'every minute', { at: [564, 108] }],
            [[[668, 156], [668, 64]], 'result', { at: [668, 108] }],
            [[[512, 188], [208, 188]], 'signed POST', { main: true }],
        ],
    },
};
