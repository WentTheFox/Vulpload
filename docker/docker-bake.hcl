#   docker buildx bake -f docker/docker-bake.hcl --set '*.platform=linux/arm64'
variable "REGISTRY" { default = "ghcr.io/wentthefox" }
variable "TAGS" { default = "dev" }

group "default" { targets = ["fpm", "web"] }

target "_common" {
  context    = "."
  dockerfile = "docker/Dockerfile"
  platforms  = ["linux/amd64", "linux/arm64"]
}

target "fpm" {
  inherits = ["_common"]
  target   = "fpm"
  tags     = [for t in split(",", TAGS) : "${REGISTRY}/vulpload-fpm:${t}"]
}
target "web" {
  inherits = ["_common"]
  target   = "web"
  tags     = [for t in split(",", TAGS) : "${REGISTRY}/vulpload-web:${t}"]
}
