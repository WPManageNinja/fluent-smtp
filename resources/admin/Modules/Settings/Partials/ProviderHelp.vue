<template>
    <!--
        The steps to get a provider's keys, from its `help` entry in config.php. The
        strings are the plugin's own, with links built there, so v-html is safe here.
    -->
    <div v-if="help" class="fss_sidebar_card">
        <h3>{{ help.title }}</h3>
        <ol>
            <li v-for="(step, i) in help.steps" :key="i" v-html="step"></li>
        </ol>
        <a v-if="help.doc" class="fss_sidebar_link" target="_blank" rel="noopener" :href="help.doc">{{ $t('Read the full guide') }}</a>
    </div>
</template>

<script>
export default {
    name: 'ProviderHelp',
    props: ['provider'],
    computed: {
        help() {
            return this.provider && this.provider.help && this.provider.help.steps ? this.provider.help : null;
        }
    }
};
</script>
