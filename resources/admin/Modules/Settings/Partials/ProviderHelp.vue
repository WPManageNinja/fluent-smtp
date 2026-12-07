<template>
    <!--
        The steps to get a provider's keys, from its `help` entry in config.php. The
        text and link labels are escaped there (esc_html__) and the links are the
        plugin's own, so a translation cannot add markup to what v-html renders.
    -->
    <div v-if="help" class="fss_sidebar_card">
        <h3>{{ help.title }}</h3>
        <ol>
            <li v-for="(step, i) in steps" :key="i" v-html="step"></li>
        </ol>
        <a v-if="help.doc" class="fss_sidebar_link" target="_blank" rel="noopener" :href="help.doc">{{ $t('Read the full guide') }}</a>
    </div>
</template>

<script>
export default {
    name: 'ProviderHelp',
    props: ['provider', 'connection', 'is_new'],
    computed: {
        /*
         * A link with Cloudflare's `:account` placeholder makes the user pick an account.
         * Once an Account ID is typed in, the link goes straight to that account. Only a
         * 32-character hex ID is used, so nothing else typed ends up in the URL.
         */
        steps() {
            const accountId = String((this.connection && this.connection.account_id) || '').trim();
            if (!/^[a-f0-9]{32}$/i.test(accountId)) {
                return this.help.steps;
            }
            return this.help.steps.map(step => step.split('/:account/').join('/' + accountId + '/'));
        },
        help() {
            return this.provider && this.provider.help && this.provider.help.steps ? this.provider.help : null;
        }
    }
};
</script>
