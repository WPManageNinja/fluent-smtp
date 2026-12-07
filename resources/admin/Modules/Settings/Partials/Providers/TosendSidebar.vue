<template>
    <!--
        Help beside a new toSend connection: what toSend is, while no key is entered,
        and how to get a key. Keep the facts in step with tosend.com/pricing: a 30-day
        trial, then a monthly plan; there is no free tier, and no deliverability claims.
    -->
    <div class="tosend_sidebar">
        <div v-if="showIntro" class="fss_sidebar_card">
            <h3>{{ $t('New to toSend?') }}</h3>
            <p>{{ $t('Transactional and opt-in marketing email for WordPress sites.') }}</p>
            <ul class="tosend_facts">
                <li>{{ $t('30-day free trial with 5,000 emails') }}</li>
                <li>{{ $t('No card needed to start') }}</li>
                <li>{{ $t('Then $5 a month, 12,500 emails included') }}</li>
            </ul>
            <el-button tag="a" target="_blank" rel="noopener" :href="signupUrl">
                {{ $t('Create a toSend account') }} &rarr;
            </el-button>
        </div>
        <provider-help :provider="provider"/>
    </div>
</template>

<script>
import ProviderHelp from '../ProviderHelp.vue';

export default {
    name: 'TosendSidebar',
    components: { ProviderHelp },
    props: ['connection', 'provider', 'is_new'],
    computed: {
        // Only on a new connection, and only until a key is entered: an existing
        // connection whose key is being replaced is already a toSend account.
        showIntro() {
            return !!this.is_new && this.connection.key_store !== 'wp_config' && !this.connection.api_key;
        },
        signupUrl() {
            return 'https://dash.tosend.com/register?utm_source=fluentsmtp&utm_medium=plugin&utm_campaign=connection-form';
        }
    }
};
</script>

<style lang="scss">
.tosend_sidebar {
    display: flex;
    flex-direction: column;
    gap: 16px;
}

.tosend_facts {
    list-style: none;
    margin: 12px 0 16px;
    padding: 0;

    li {
        display: flex;
        align-items: baseline;
        gap: 8px;
        margin: 0 0 6px;
        color: var(--fsm-text);

        &::before {
            content: "";
            flex: none;
            width: 6px;
            height: 6px;
            border-radius: 50%;
            background: #4D2243;
            transform: translateY(-2px);
        }
    }
}
</style>
