# Written by `whity check`. The product's app image: Whity's, with the plugin
# and product.json in it. The queue worker and the scheduler use it too.
ARG WHITY
FROM ${WHITY}
COPY plugin/ /app/plugins/{{plugin}}/
COPY product.json /app/product.json
