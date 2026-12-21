FROM golang:1.24-alpine AS build
WORKDIR /src
COPY go.mod main.go ./
RUN CGO_ENABLED=0 go build -trimpath -ldflags="-s -w" -o /event-directory .

FROM alpine:3.21
RUN apk add --no-cache ca-certificates && adduser -D -u 10001 directory
USER directory
COPY --from=build /event-directory /event-directory
EXPOSE 8080
ENTRYPOINT ["/event-directory"]
