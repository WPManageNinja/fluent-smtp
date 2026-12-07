<template>
    <!--
        The grid of providers, and only the grid.

        It used to hold two states - the grid, and the plate showing what you had picked
        with a `change` button under it - and switch between them on state of its own.
        That made the plate un-placeable: on the connection screen it belongs in the page
        heading beside the title, which is not where this component renders. The plate is
        the caller's now, and this is the picker.

        A provider marked `recommended` in config.php (toSend, made by the FluentSMTP
        team) is shown two ways. With `featured` - the first-run screen, where a new site
        picks its first service - it gets a row of its own above the grid. Everywhere
        else it stays one tile among the rest, first, with a small badge. The tile itself
        is never restyled, so the grid stays a fair list.
    -->
    <div class="fss_provider_picker">
        <template v-if="featured && recommended">
            <p class="fss_picker_label">{{ $t('Recommended provider') }}</p>
            <button type="button" class="fss_recommended_card"
                    :class="{ is_active: connection.provider === recommended.key }"
                    @click="pick(recommended.key)">
                <span class="fss_recommended_logo">
                    <img :alt="recommended.title" :src="recommended.image"/>
                </span>
                <span class="fss_recommended_body">
                    <span class="fss_recommended_title">{{ recommended.title }}</span>
                    <span class="fss_recommended_text">{{ recommended.recommended_text }}</span>
                    <span v-if="recommended.recommended_points" class="fss_recommended_points">
                        <span v-for="point in recommended.recommended_points" :key="point">{{ point }}</span>
                    </span>
                </span>
                <span class="el-button el-button--primary fss_recommended_cta">
                    {{ $t('Use %s', recommended.title) }}
                </span>
            </button>
            <p class="fss_picker_label">{{ $t('Or choose another service') }}</p>
        </template>

        <el-radio-group class="fss_connections" v-model="connection.provider" @change="$emit('picked')">
            <!--
                A click sets the provider itself, then emits `picked`. A native radio emits
                no change event when the option already checked is clicked again, so the
                click has to close the picker. But closing it unmounts the radio before its
                own change event updates the model, so the click sets the model first;
                otherwise a switch from one service to another closed the picker on the old
                service's form.
            -->
            <el-radio-button :class="'con_'+providerName" v-for="(provider, providerName) in gridProviders"
                             :key="providerName" :value="providerName" @click="pick(providerName)">
                <span v-if="provider.recommended && !featured" class="fss_recommended_badge">{{ $t('Recommended') }}</span>
                <img :title="provider.title" :alt="provider.title" :src="provider.image"/>
            </el-radio-button>
        </el-radio-group>
    </div>
</template>

<script type="text/babel">
export default {
    name: 'ConnectionSelector',
    props: {
        connection: { type: Object, required: true },
        providers: { type: Object, required: true },
        featured: { type: Boolean, default: false }
    },
    emits: ['picked'],
    computed: {
        recommended() {
            const key = Object.keys(this.providers).find(name => this.providers[name].recommended);
            return key ? { ...this.providers[key], key } : null;
        },
        // With the recommended provider in its own row, the grid lists the others.
        gridProviders() {
            if (!this.featured || !this.recommended) {
                return this.providers;
            }
            const rest = {};
            Object.keys(this.providers).forEach(name => {
                if (name !== this.recommended.key) {
                    rest[name] = this.providers[name];
                }
            });
            return rest;
        }
    },
    methods: {
        pick(providerName) {
            this.connection.provider = providerName;
            this.$emit('picked');
        }
    }
}
</script>
