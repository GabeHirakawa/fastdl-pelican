# syntax=docker/dockerfile:1
FROM golang:1.24-alpine AS build
WORKDIR /src
COPY go.mod ./
COPY *.go ./
ARG VERSION=dev
RUN CGO_ENABLED=0 go build -trimpath -ldflags "-s -w -X main.Version=${VERSION}" -o /fastdl-agent .

FROM alpine:3.20
# The reference bzip2 program produces the files Source clients expect.
RUN apk add --no-cache bzip2 ca-certificates
COPY --from=build /fastdl-agent /usr/local/bin/fastdl-agent
ENV VOLUMES_DIR=/volumes
ENTRYPOINT ["/usr/local/bin/fastdl-agent"]
